<?php

namespace Tests\Feature\CashRegister;

use App\Models\CashMovement;
use App\Models\Customer;
use App\Models\LoyaltyMovement;
use App\Models\Product;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Shop;
use App\Models\User;
use App\Services\ManagerApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Étape 5 de la caisse : fidélité, validation par le gérant (code PIN), écran client,
 * suivi des caisses en direct.
 */
class CheckoutStage5Test extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private Product $chair;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Shop::factory()->create();
        $this->owner = User::factory()->create(['role' => 'super_admin', 'shop_id' => $this->shop->id]);
        $this->shop->update(['user_id' => $this->owner->id]);
        $this->subscribeOwnerOf($this->shop);

        $this->chair = Product::factory()->create([
            'shop_id' => $this->shop->id, 'stock_quantity' => 50, 'track_stock' => true,
            'tax_rate' => 0, 'selling_price' => 10000,
        ]);
        $this->customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
    }

    private function url(string $path, ?User $as = null): string
    {
        return '/' . ($as ?? $this->owner)->accountCode() . '/' . $path;
    }

    private function sell(float $cash, array $attrs = [], ?User $as = null, int $qty = 1, float $price = 10000)
    {
        $as ??= $this->owner;
        $this->atRegister($as, $this->shop);

        return $this->actingAs($as)->post($this->url('ventes', $as), array_merge([
            'shop_id' => $this->shop->id,
            'payment_method' => 'cash',
            'amount_paid' => $cash,
            'payments' => $cash > 0 ? [['method' => 'cash', 'amount' => $cash]] : [],
            'items' => [['product_id' => $this->chair->id, 'quantity' => $qty, 'unit_price' => $price]],
        ], $attrs));
    }

    private function user(string $role, array $modules): User
    {
        $user = User::factory()->create(['role' => $role, 'shop_id' => $this->shop->id]);
        foreach ($modules as $module => [$v, $c, $e, $d]) {
            $user->permissions()->create(['module' => $module, 'can_view' => $v, 'can_create' => $c, 'can_edit' => $e, 'can_delete' => $d]);
        }

        return $user->fresh();
    }

    private function cashier(): User
    {
        return $this->user('cashier', ['sales' => [1, 1, 0, 0], 'cash_register' => [1, 1, 1, 0], 'returns' => [1, 1, 0, 0]]);
    }

    private function manager(string $pin = '2468'): User
    {
        $manager = $this->user('manager', ['sales' => [1, 1, 1, 1], 'cash_register' => [1, 1, 1, 1], 'returns' => [1, 1, 1, 1]]);
        ManagerApproval::setPin($manager, $pin);

        return $manager->fresh();
    }

    private function enableLoyalty(): void
    {
        $this->shop->update(['loyalty_enabled' => true, 'loyalty_earn_per' => 1000, 'loyalty_point_value' => 10, 'loyalty_min_redeem' => 100]);
    }

    private function givePoints(int $points): void
    {
        LoyaltyMovement::create(['shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'points' => $points, 'type' => 'adjust']);
    }

    /** Le jeton que la caisse obtient quand le gérant tape son code. */
    private function approve(User $cashier, string $action, string $pin = '2468'): ?string
    {
        return $this->actingAs($cashier)->postJson($this->url('caisse/validation', $cashier), [
            'pin' => $pin, 'action' => $action, 'shop_id' => $this->shop->id,
        ])->json('token');
    }

    // --- Fidélité ---------------------------------------------------------------

    public function test_a_shop_without_loyalty_gives_no_points(): void
    {
        $this->sell(25000, ['customer_id' => $this->customer->id], null, 1, 25000)->assertSessionHasNoErrors();

        $this->assertSame(0, LoyaltyMovement::count());
        $this->assertSame(0, Sale::sole()->loyalty_points_earned);
    }

    public function test_a_named_customer_earns_points_on_what_they_pay(): void
    {
        $this->enableLoyalty();

        $this->sell(25500, ['customer_id' => $this->customer->id], null, 1, 25500)->assertSessionHasNoErrors();
        $this->sell(25000, [], null, 1, 25000)->assertSessionHasNoErrors();   // client de passage

        $this->assertSame(25, $this->customer->loyaltyPoints());
        $this->assertSame(1, LoyaltyMovement::count());
        $this->assertSame(25, Sale::where('customer_id', $this->customer->id)->sole()->loyalty_points_earned);
    }

    /** Pas de points sur le crédit : ils arrivent quand le client règle sa dette. */
    public function test_credit_earns_points_only_once_paid(): void
    {
        $this->enableLoyalty();

        $this->sell(10000, ['customer_id' => $this->customer->id], null, 1, 25000)->assertSessionHasNoErrors();
        $sale = Sale::sole();
        $this->assertSame(15000.0, (float) $sale->remaining_amount);
        $this->assertSame(10, $this->customer->loyaltyPoints());

        $this->actingAs($this->owner)->post($this->url("ventes/{$sale->id}/pay-credit"), [
            'payment_amount' => 15000, 'payment_method' => 'cash',
        ]);
        $this->assertSame(25, $this->customer->fresh()->loyaltyPoints());
    }

    public function test_points_pay_part_of_a_sale_like_store_credit(): void
    {
        $this->enableLoyalty();
        $this->givePoints(150);

        $this->sell(9000, ['customer_id' => $this->customer->id, 'loyalty_points_used' => 100])->assertSessionHasNoErrors();

        $sale = Sale::sole();
        $this->assertSame('completed', $sale->status);
        $this->assertSame(10000.0, (float) $sale->amount_paid);
        $this->assertSame(1000.0, (float) $sale->loyalty_amount);
        $this->assertSame(100, $sale->loyalty_points_used);
        // Les points ne sont pas de l'argent : rien n'entre dans le tiroir pour eux.
        $this->assertSame(9000.0, (float) $sale->payments()->sum('amount'));
        // 150 − 100 utilisés + 9 gagnés sur les 9 000 payés.
        $this->assertSame(59, $this->customer->loyaltyPoints());
    }

    public function test_points_are_refused_below_the_minimum_over_the_balance_or_without_customer(): void
    {
        $this->enableLoyalty();
        $this->givePoints(150);

        $this->sell(9500, ['customer_id' => $this->customer->id, 'loyalty_points_used' => 50])->assertSessionHasErrors('loyalty_points_used');
        $this->sell(8000, ['customer_id' => $this->customer->id, 'loyalty_points_used' => 200])->assertSessionHasErrors('loyalty_points_used');
        $this->sell(9000, ['loyalty_points_used' => 100])->assertSessionHasErrors('loyalty_points_used');
        // Plus de points que ce qui reste à payer : 2 000 F de points sur une vente à 1 000.
        $this->sell(0, ['customer_id' => $this->customer->id, 'loyalty_points_used' => 150], null, 1, 1000)->assertSessionHasErrors('loyalty_points_used');

        $this->assertSame(0, Sale::count());
        $this->assertSame(150, $this->customer->loyaltyPoints());
    }

    public function test_a_return_takes_back_the_points_of_returned_items(): void
    {
        $this->enableLoyalty();
        $this->sell(30000, ['customer_id' => $this->customer->id], null, 3)->assertSessionHasNoErrors();
        $sale = Sale::sole();
        $this->assertSame(30, $this->customer->loyaltyPoints());

        $this->actingAs($this->owner)->post($this->url("caisse/retour/{$sale->id}"), [
            'refund_method' => 'cash',
            'lines' => [['sale_item_id' => $sale->items()->sole()->id, 'quantity' => 2, 'reason' => 'defective']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(10, $this->customer->fresh()->loyaltyPoints());
        $this->assertSame(10, $sale->fresh()->loyalty_points_earned);
    }

    public function test_cancel_gives_points_back_and_restore_spends_them_again(): void
    {
        $this->enableLoyalty();
        $this->givePoints(150);
        $this->sell(9000, ['customer_id' => $this->customer->id, 'loyalty_points_used' => 100])->assertSessionHasNoErrors();
        $sale = Sale::sole();
        $this->assertSame(59, $this->customer->loyaltyPoints());

        $this->actingAs($this->owner)->delete($this->url("ventes/{$sale->id}"))->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertSame(150, $this->customer->loyaltyPoints());   // +100 rendus, −9 gagnés retirés

        $this->actingAs($this->owner)->patch($this->url("ventes/{$sale->id}/reactiver"))->assertSessionHasNoErrors();
        $this->assertSame('completed', $sale->fresh()->status);
        $this->assertSame(59, $this->customer->loyaltyPoints());
    }

    public function test_restore_is_refused_when_the_points_were_spent_meanwhile(): void
    {
        $this->enableLoyalty();
        $this->givePoints(100);
        $this->sell(9000, ['customer_id' => $this->customer->id, 'loyalty_points_used' => 100])->assertSessionHasNoErrors();
        $sale = Sale::sole();
        $this->actingAs($this->owner)->delete($this->url("ventes/{$sale->id}"));
        $this->givePoints(-100);   // dépensés ailleurs depuis

        $this->actingAs($this->owner)->patch($this->url("ventes/{$sale->id}/reactiver"))->assertSessionHas('error');

        $this->assertSame('cancelled', $sale->fresh()->status);
        $this->assertSame(0, $this->customer->loyaltyPoints());
    }

    public function test_the_receipt_shows_points_earned_and_the_balance(): void
    {
        $this->enableLoyalty();
        $this->sell(12000, ['customer_id' => $this->customer->id], null, 1, 12000)->assertSessionHasNoErrors();

        $html = $this->actingAs($this->owner)->get($this->url('ventes/' . Sale::sole()->id . '/ticket-caisse'))->assertOk()->getContent();
        $this->assertStringContainsString(__('documents.loyalty_balance', [], $this->shop->locale ?: 'fr'), $html);
        $this->assertStringContainsString('+12', $html);
    }

    // --- Validation par le gérant ------------------------------------------------

    public function test_a_manager_pin_lets_a_cashier_go_over_the_cap_once(): void
    {
        $this->shop->update(['max_cashier_discount' => 10]);
        $manager = $this->manager();
        $cashier = $this->cashier();

        $this->sell(5000, [], $cashier, 1, 5000)->assertSessionHasErrors('items.0.unit_price');

        $token = $this->approve($cashier, 'discount');
        $this->assertNotNull($token);
        $this->sell(5000, ['approval_token' => $token], $cashier, 1, 5000)->assertSessionHasNoErrors();
        $this->assertSame($manager->id, Sale::sole()->discount_approved_by);

        // Un jeton ne sert qu'une fois.
        $this->sell(5000, ['approval_token' => $token], $cashier, 1, 5000)->assertSessionHasErrors('items.0.unit_price');
        $this->assertSame(1, Sale::count());
    }

    public function test_a_token_only_unlocks_the_action_and_cashier_it_was_given_for(): void
    {
        $this->shop->update(['max_cashier_discount' => 10]);
        $this->manager();
        $cashier = $this->cashier();
        $other = $this->cashier();

        $cashOutToken = $this->approve($cashier, 'cash_out');
        $this->sell(5000, ['approval_token' => $cashOutToken], $cashier, 1, 5000)->assertSessionHasErrors('items.0.unit_price');

        $discountToken = $this->approve($cashier, 'discount');
        $this->sell(5000, ['approval_token' => $discountToken], $other, 1, 5000)->assertSessionHasErrors('items.0.unit_price');

        $this->assertSame(0, Sale::count());
    }

    public function test_a_wrong_pin_or_another_accounts_manager_is_refused(): void
    {
        $this->manager('2468');
        $cashier = $this->cashier();

        $strangerShop = Shop::factory()->create();
        $stranger = User::factory()->create(['role' => 'super_admin', 'shop_id' => $strangerShop->id]);
        $strangerShop->update(['user_id' => $stranger->id]);
        ManagerApproval::setPin($stranger, '1357');

        $this->actingAs($cashier)->postJson($this->url('caisse/validation', $cashier), ['pin' => '0000', 'action' => 'discount', 'shop_id' => $this->shop->id])
            ->assertStatus(422)->assertJsonValidationErrors('pin');
        $this->actingAs($cashier)->postJson($this->url('caisse/validation', $cashier), ['pin' => '1357', 'action' => 'discount', 'shop_id' => $this->shop->id])
            ->assertStatus(422);
        // Une boutique d'un autre compte : refusé avant même de regarder le code.
        $this->actingAs($cashier)->postJson($this->url('caisse/validation', $cashier), ['pin' => '2468', 'action' => 'discount', 'shop_id' => $strangerShop->id])
            ->assertForbidden();
    }

    public function test_pin_attempts_are_throttled(): void
    {
        $this->manager();
        $cashier = $this->cashier();
        for ($i = 0; $i < 6; $i++) {
            $this->actingAs($cashier)->postJson($this->url('caisse/validation', $cashier), ['pin' => '0000', 'action' => 'discount', 'shop_id' => $this->shop->id]);
        }

        $this->actingAs($cashier)->postJson($this->url('caisse/validation', $cashier), ['pin' => '2468', 'action' => 'discount', 'shop_id' => $this->shop->id])
            ->assertStatus(429);
    }

    public function test_a_cashier_cash_out_needs_the_manager(): void
    {
        $manager = $this->manager();
        $cashier = $this->cashier();
        $this->sell(20000, [], $cashier, 2);
        $session = RegisterSession::openFor($cashier);

        $this->actingAs($cashier)->post($this->url("caisse/sessions/{$session->id}/sortie", $cashier), ['amount' => 5000, 'reason' => 'Carburant'])
            ->assertSessionHasErrors('approval');
        $this->assertSame(0, CashMovement::count());

        $token = $this->approve($cashier, 'cash_out');
        $this->actingAs($cashier)->post($this->url("caisse/sessions/{$session->id}/sortie", $cashier), ['amount' => 5000, 'reason' => 'Carburant', 'approval_token' => $token])
            ->assertSessionHasNoErrors();
        $this->assertSame($manager->id, CashMovement::sole()->approved_by);
    }

    public function test_a_closing_difference_over_5000_needs_the_manager(): void
    {
        $manager = $this->manager();
        $cashier = $this->cashier();
        $this->sell(20000, [], $cashier, 2);
        $session = RegisterSession::openFor($cashier);
        $expected = $session->expectedCash();
        $close = fn (float $counted, ?string $token = null, ?User $as = null) => $this->actingAs($as ?? $cashier)
            ->post($this->url("caisse/sessions/{$session->id}/cloture", $as ?? $cashier), [
                'counted_cash' => $counted, 'closing_notes' => 'Écart constaté', 'approval_token' => $token,
            ]);

        // Manque ou surplus, c'est la même règle.
        $close($expected - 5001)->assertSessionHasErrors('approval');
        $close($expected + 5001)->assertSessionHasErrors('approval');
        // Un jeton donné pour autre chose ne vaut rien ici.
        $close($expected - 5001, $this->approve($cashier, 'cash_out'))->assertSessionHasErrors('approval');
        $this->assertTrue($session->fresh()->isOpen());

        $close($expected - 5001, $this->approve($cashier, 'close_difference'))->assertSessionHasNoErrors();
        $this->assertFalse($session->fresh()->isOpen());
        $this->assertSame($manager->name, $session->fresh()->closing_approved_by_name);

        $this->actingAs($cashier)->get($this->url("caisse/sessions/{$session->id}", $cashier))
            ->assertInertia(fn ($page) => $page
                ->where('session.closing_approved_by_name', $manager->name)
                ->where('session.closing_approval_above', 5000));
    }

    public function test_a_difference_of_exactly_5000_closes_without_the_manager(): void
    {
        $cashier = $this->cashier();
        $this->sell(20000, [], $cashier, 2);
        $session = RegisterSession::openFor($cashier);

        $this->actingAs($cashier)->post($this->url("caisse/sessions/{$session->id}/cloture", $cashier), [
            'counted_cash' => $session->expectedCash() - 5000, 'closing_notes' => 'Monnaie mal rendue',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($session->fresh()->isOpen());
        $this->assertNull($session->fresh()->closing_approved_by_name);
    }

    public function test_a_manager_closes_alone_whatever_the_difference(): void
    {
        $manager = $this->manager();
        $this->sell(20000, [], $manager, 2);
        $session = RegisterSession::openFor($manager);

        $this->actingAs($manager)->post($this->url("caisse/sessions/{$session->id}/cloture", $manager), [
            'counted_cash' => 0, 'closing_notes' => 'Tiroir vidé',
        ])->assertSessionHasNoErrors();

        $this->assertFalse($session->fresh()->isOpen());
    }

    public function test_a_cashier_refund_needs_the_manager_but_not_the_owner(): void
    {
        $manager = $this->manager();
        $cashier = $this->cashier();
        $this->sell(30000, [], $cashier, 3);
        $sale = Sale::sole();
        $line = fn (int $qty) => ['refund_method' => 'cash', 'lines' => [['sale_item_id' => $sale->items()->sole()->id, 'quantity' => $qty, 'reason' => 'defective']]];

        $this->actingAs($cashier)->post($this->url("caisse/retour/{$sale->id}", $cashier), $line(1))->assertSessionHasErrors('approval');
        $this->assertSame(0, SaleReturn::count());

        $token = $this->approve($cashier, 'return');
        $this->actingAs($cashier)->post($this->url("caisse/retour/{$sale->id}", $cashier), $line(1) + ['approval_token' => $token])->assertSessionHasNoErrors();
        $this->assertSame($manager->id, SaleReturn::sole()->approved_by);

        $this->atRegister($this->owner, $this->shop);
        $this->actingAs($this->owner)->post($this->url("caisse/retour/{$sale->id}"), $line(1))->assertSessionHasNoErrors();
        $this->assertSame(2, SaleReturn::count());
    }

    public function test_only_managers_set_a_pin_and_it_is_stored_hashed(): void
    {
        $cashier = $this->cashier();
        $this->actingAs($cashier)->put($this->url('profile/code-pin', $cashier), ['current_password' => 'password', 'pin' => '1234', 'pin_confirmation' => '1234'])
            ->assertForbidden();

        $manager = $this->user('manager', []);
        $this->actingAs($manager)->put($this->url('profile/code-pin', $manager), ['current_password' => 'wrong', 'pin' => '1234', 'pin_confirmation' => '1234'])
            ->assertSessionHasErrors('current_password');
        $this->actingAs($manager)->put($this->url('profile/code-pin', $manager), ['current_password' => 'password', 'pin' => '12', 'pin_confirmation' => '12'])
            ->assertSessionHasErrors('pin');
        $this->actingAs($manager)->put($this->url('profile/code-pin', $manager), ['current_password' => 'password', 'pin' => '1234', 'pin_confirmation' => '1234'])
            ->assertSessionHasNoErrors();

        $stored = $manager->fresh()->approval_pin;
        $this->assertNotSame('1234', $stored);
        $this->assertTrue(Hash::check('1234', $stored));
        $this->assertArrayNotHasKey('approval_pin', $manager->fresh()->toArray());
    }

    // --- Écran client -------------------------------------------------------------

    public function test_the_customer_display_follows_the_register_until_it_closes(): void
    {
        $session = $this->atRegister($this->owner, $this->shop);

        $code = $this->actingAs($this->owner)->postJson($this->url("caisse/sessions/{$session->id}/ecran"))->assertOk()->json('code');
        $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', $code);

        $this->actingAs($this->owner)->postJson($this->url("caisse/sessions/{$session->id}/ecran/etat"), [
            'status' => 'cart', 'total' => 20000,
            'lines' => [['name' => 'Chaise', 'quantity' => 2, 'unit_price' => 10000, 'total' => 20000]],
        ])->assertOk();

        // L'écran n'est pas connecté : la page et son état sont publics, derrière le code.
        auth()->logout();
        $this->get('/ecran/' . strtolower($code))->assertOk();
        $this->getJson("/ecran/{$code}/etat")->assertOk()
            ->assertJsonPath('state.status', 'cart')
            ->assertJsonPath('state.lines.0.name', 'Chaise')
            ->assertJsonPath('shop', $this->shop->name);

        // Un nouveau code remplace l'ancien ; la clôture les éteint tous.
        $new = $this->actingAs($this->owner)->postJson($this->url("caisse/sessions/{$session->id}/ecran"), ['rotate' => true])->json('code');
        $this->assertNotSame($code, $new);
        $this->getJson("/ecran/{$code}/etat")->assertNotFound();

        $session->update(['closed_at' => now(), 'expected_cash' => 0, 'counted_cash' => 0]);
        $this->getJson("/ecran/{$new}/etat")->assertNotFound();
    }

    public function test_only_the_cashier_of_the_session_drives_its_display(): void
    {
        $session = $this->atRegister($this->owner, $this->shop);
        $other = $this->cashier();

        $this->actingAs($other)->postJson($this->url("caisse/sessions/{$session->id}/ecran", $other))->assertForbidden();
        $this->actingAs($other)->postJson($this->url("caisse/sessions/{$session->id}/ecran/etat", $other), ['status' => 'idle', 'total' => 0])->assertForbidden();
    }

    // --- Suivi en direct ------------------------------------------------------------

    public function test_managers_follow_open_registers_with_their_alerts(): void
    {
        $cashier = $this->cashier();
        $this->sell(0, ['payments' => [['method' => 'wave', 'amount' => 10000]], 'payment_method' => 'wave', 'amount_paid' => 10000], $cashier);

        $strangerShop = Shop::factory()->create();
        $stranger = User::factory()->create(['role' => 'super_admin', 'shop_id' => $strangerShop->id]);
        $strangerShop->update(['user_id' => $stranger->id]);
        $this->atRegister($stranger, $strangerShop);

        $manager = $this->manager();
        $this->actingAs($manager)->get($this->url('caisse/direct', $manager))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('CashRegisters/Live')
                ->has('open', 1)
                ->where('open.0.revenue', 10000)
                ->where('open.0.sales_count', 1)
                ->where('open.0.momo_missing', 1)
                ->where('open.0.alerts', ['momo_missing']));

        $this->actingAs($cashier)->get($this->url('caisse/direct', $cashier))->assertForbidden();
    }
}
