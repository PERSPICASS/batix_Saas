<?php

namespace Tests\Feature\CashRegister;

use App\Models\CashRegister;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\HeldSale;
use App\Models\Product;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Les sessions de caisse : sans caisse ouverte on n'encaisse pas au comptoir, tout ce
 * qui se passe pendant la session y est rattaché, et la clôture compare les espèces
 * attendues à celles comptées.
 */
class RegisterSessionTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private CashRegister $register;
    private Product $chair;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Shop::factory()->create();
        $this->owner = User::factory()->create(['role' => 'super_admin', 'shop_id' => $this->shop->id]);
        $this->shop->update(['user_id' => $this->owner->id]);
        $this->subscribeOwnerOf($this->shop);
        $this->register = $this->shop->cashRegisters()->firstOrFail();

        $this->chair = Product::factory()->create([
            'shop_id' => $this->shop->id, 'stock_quantity' => 20, 'track_stock' => true,
            'tax_rate' => 0, 'selling_price' => 10000,
        ]);
    }

    private function url(string $path, ?User $as = null): string
    {
        return '/' . ($as ?? $this->owner)->accountCode() . '/' . $path;
    }

    private function open(float $float = 5000, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post($this->url('caisse/sessions', $as), [
            'cash_register_id' => $this->register->id,
            'opening_float' => $float,
        ]);
    }

    private function sell(array $payments, int $qty = 1, array $attrs = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->owner)->post($this->url('ventes', $as), array_merge([
            'shop_id' => $this->shop->id,
            'payment_method' => 'cash',
            'amount_paid' => array_sum(array_column($payments, 'amount')),
            'payments' => $payments,
            'items' => [['product_id' => $this->chair->id, 'quantity' => $qty, 'unit_price' => 10000]],
        ], $attrs));
    }

    private function lastSession(): RegisterSession
    {
        return RegisterSession::latest('id')->firstOrFail();
    }

    private function cashier(): User
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'shop_id' => $this->shop->id]);
        foreach (['sales' => [1, 1, 0, 0], 'cash_register' => [1, 1, 1, 0]] as $module => [$v, $c, $e, $d]) {
            $cashier->permissions()->create(['module' => $module, 'can_view' => $v, 'can_create' => $c, 'can_edit' => $e, 'can_delete' => $d]);
        }

        return $cashier->fresh();
    }

    public function test_every_new_shop_gets_a_first_register(): void
    {
        $this->assertSame('Caisse 1', $this->register->name);
    }

    public function test_the_counter_refuses_a_sale_until_the_register_is_open(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]])->assertSessionHasErrors('register_session');

        $this->assertSame(0, Sale::count());
        $this->assertSame(20.0, $this->chair->fresh()->stock_quantity);
    }

    public function test_a_sale_and_its_payments_belong_to_the_open_session(): void
    {
        $this->open()->assertSessionHasNoErrors();
        $this->sell([['method' => 'wave', 'amount' => 5000], ['method' => 'cash', 'amount' => 6000]])->assertSessionHasNoErrors();

        $session = $this->lastSession();
        $sale = Sale::sole();
        $this->assertSame($session->id, $sale->register_session_id);
        $this->assertSame([$session->id], $sale->payments()->pluck('register_session_id')->unique()->values()->all());
        $this->assertSame(['cash' => 5000.0, 'wave' => 5000.0], $session->totalsByMethod());
    }

    /** Fond + espèces − sortie − remboursement en espèces ; la Wave n'est pas dans le tiroir. */
    public function test_expected_cash_follows_everything_that_touched_the_drawer(): void
    {
        $this->open(5000);
        $this->sell([['method' => 'cash', 'amount' => 20000]], 2);        // +20 000
        $this->sell([['method' => 'wave', 'amount' => 10000]]);           // pas d'espèces
        $session = $this->lastSession();

        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/sortie"), [
            'amount' => 3000, 'reason' => 'Carburant',
        ])->assertSessionHasNoErrors();                                   // −3 000

        $first = Sale::orderBy('id')->firstOrFail();
        $this->actingAs($this->owner)->postJson($this->url("ventes/{$first->id}/retours"), [
            'sale_item_id' => $first->items()->firstOrFail()->id,
            'quantity_returned' => 1, 'refund_method' => 'cash', 'reason' => 'not_satisfied',
        ])->assertSuccessful();                                           // −10 000

        $this->assertEquals(12000, $session->fresh()->expectedCash());
    }

    /** Un retour sur une vente à crédit efface la dette : aucun billet ne sort. */
    public function test_a_return_on_an_unpaid_credit_sale_takes_nothing_from_the_drawer(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->open(0);
        $this->sell([], 1, ['customer_id' => $customer->id, 'amount_paid' => 0]);
        $sale = Sale::sole();

        $this->actingAs($this->owner)->postJson($this->url("ventes/{$sale->id}/retours"), [
            'sale_item_id' => $sale->items()->firstOrFail()->id,
            'quantity_returned' => 1, 'refund_method' => 'cash', 'reason' => 'not_satisfied',
        ])->assertSuccessful();

        $this->assertEquals(0, $this->lastSession()->expectedCash());
    }

    public function test_a_credit_repayment_lands_in_the_session_of_whoever_takes_it(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->open(0);
        $this->sell([], 1, ['customer_id' => $customer->id, 'amount_paid' => 0]);
        $sale = Sale::sole();

        $this->actingAs($this->owner)->post($this->url("creances/{$sale->id}/payer"), [
            'amount' => 4000, 'payment_method' => 'cash',
        ])->assertSessionHasNoErrors();

        $this->assertEquals(4000, $this->lastSession()->expectedCash());
    }

    public function test_a_register_and_a_cashier_each_hold_one_open_session(): void
    {
        $this->open()->assertSessionHasNoErrors();

        $cashier = $this->cashier();
        $this->open(0, $cashier)->assertSessionHasErrors('cash_register_id');

        $second = $this->shop->cashRegisters()->create(['name' => 'Caisse 2']);
        $this->actingAs($this->owner)->post($this->url('caisse/sessions'), [
            'cash_register_id' => $second->id, 'opening_float' => 0,
        ])->assertSessionHasErrors('cash_register_id');

        $this->assertSame(1, RegisterSession::count());
    }

    public function test_cash_out_cannot_exceed_the_drawer_and_can_also_be_an_expense(): void
    {
        $this->open(5000);
        $session = $this->lastSession();

        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/sortie"), [
            'amount' => 6000, 'reason' => 'Trop',
        ])->assertSessionHasErrors('amount');

        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/sortie"), [
            'amount' => 2000, 'reason' => 'Carburant', 'as_expense' => true,
        ])->assertSessionHasNoErrors();

        $expense = Expense::sole();
        $this->assertEquals(2000, (float) $expense->amount);
        $this->assertSame($expense->id, $session->movements()->sole()->expense_id);
    }

    public function test_closing_freezes_expected_and_counted_cash(): void
    {
        $this->open(5000);
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        $session = $this->lastSession();

        // Un écart sans motif ne passe pas.
        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/cloture"), ['counted_cash' => 14500])
            ->assertSessionHasErrors('closing_notes');
        $this->assertTrue($session->fresh()->isOpen());

        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/cloture"), [
            'counted_cash' => 14500, 'closing_notes' => 'Pièce de 500 manquante',
        ])->assertRedirect();

        $session->refresh();
        $this->assertFalse($session->isOpen());
        $this->assertEquals(15000, (float) $session->expected_cash);
        $this->assertEquals(14500, (float) $session->counted_cash);

        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/cloture"), ['counted_cash' => 1])
            ->assertSessionHasErrors();
        $this->sell([['method' => 'cash', 'amount' => 10000]])->assertSessionHasErrors('register_session');
    }

    public function test_another_cashier_cannot_close_my_register(): void
    {
        $cashier = $this->cashier();
        $this->open(0, $cashier)->assertSessionHasNoErrors();
        $session = $this->lastSession();

        $other = $this->cashier();
        $this->actingAs($other)->post($this->url("caisse/sessions/{$session->id}/cloture", $other), ['counted_cash' => 0])
            ->assertForbidden();

        // Le propriétaire du compte, lui, peut.
        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/cloture"), ['counted_cash' => 0])
            ->assertRedirect();
    }

    public function test_an_offline_sale_joins_the_session_open_when_it_was_made_and_is_never_refused(): void
    {
        $this->open(0);
        $session = $this->lastSession();
        $session->update(['opened_at' => now()->subHours(5)]);

        $payload = fn (string $at) => [
            'client_uuid' => (string) Str::uuid(), 'shop_id' => $this->shop->id, 'payment_method' => 'cash',
            'amount_paid' => 10000, 'sale_date' => $at,
            'items' => [['product_id' => $this->chair->id, 'quantity' => 1, 'unit_price' => 10000]],
        ];

        $this->actingAs($this->owner)->postJson($this->url('ventes/sync-offline'), ['sales' => [
            $payload(now()->subHours(2)->toDateTimeString()),
            $payload(now()->subHours(9)->toDateTimeString()),
        ]])->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.1.status', 'synced');

        $this->assertSame([$session->id, null], Sale::orderBy('sale_date', 'desc')->pluck('register_session_id')->all());
    }

    public function test_another_accounts_session_and_held_sales_are_out_of_reach(): void
    {
        $this->open(5000);
        $session = $this->lastSession();
        $held = HeldSale::create(['shop_id' => $this->shop->id, 'label' => 'x', 'total' => 1, 'cart' => ['items' => []]]);

        $intruder = User::factory()->create(['role' => 'super_admin']);
        $theirShop = Shop::factory()->create(['user_id' => $intruder->id]);
        $intruder->update(['shop_id' => $theirShop->id]);
        $this->subscribeOwnerOf($theirShop);
        $intruder = $intruder->fresh();

        $this->actingAs($intruder)->get($this->url("caisse/sessions/{$session->id}", $intruder))->assertNotFound();
        $this->actingAs($intruder)->post($this->url("caisse/sessions/{$session->id}/sortie", $intruder), ['amount' => 100, 'reason' => 'x'])->assertNotFound();
        $this->actingAs($intruder)->post($this->url("caisse/sessions/{$session->id}/cloture", $intruder), ['counted_cash' => 0])->assertNotFound();
        $this->actingAs($intruder)->delete($this->url("caisse/attente/{$held->id}", $intruder))->assertNotFound();

        $this->assertTrue($session->fresh()->isOpen());
        $this->assertSame(1, HeldSale::count());
    }

    public function test_a_held_sale_is_kept_then_released(): void
    {
        $this->actingAs($this->owner)->post($this->url('caisse/attente'), [
            'cash_register_id' => $this->register->id,
            'total' => 20000,
            'cart' => ['items' => [['product_id' => $this->chair->id, 'product_name' => 'Chaise', 'quantity' => 2, 'unit_price' => 10000]], 'discount_mode' => 'amount'],
        ])->assertSessionHasNoErrors();

        $held = HeldSale::sole();
        $this->assertSame('Chaise', $held->label);
        $this->assertSame(20.0, $this->chair->fresh()->stock_quantity, 'Rien n\'est réservé.');

        $this->actingAs($this->owner)->delete($this->url("caisse/attente/{$held->id}"))->assertRedirect();
        $this->assertSame(0, HeldSale::count());
    }

    public function test_the_pos_shows_the_registers_and_my_open_session(): void
    {
        $this->open(5000);

        $this->actingAs($this->owner)->get($this->url('ventes/create'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('registers.0.name', 'Caisse 1')
                ->where('registers.0.open_by', $this->owner->name)
                ->where('session.opening_float', 5000)
                ->where('session.expected_now', 5000)
            );
    }

    /**
     * La session devient obligatoire et un module absent vaut un refus : un vendeur aux
     * permissions déjà enregistrées doit recevoir « Caisse » avec la mise à jour, sinon
     * il ne peut plus vendre du tout.
     */
    public function test_the_migration_lets_existing_sellers_keep_selling(): void
    {
        $seller = User::factory()->create(['role' => 'cashier', 'shop_id' => $this->shop->id]);
        $seller->permissions()->create(['module' => 'sales', 'can_view' => true, 'can_create' => true]);
        $viewer = User::factory()->create(['role' => 'cashier', 'shop_id' => $this->shop->id]);
        $viewer->permissions()->create(['module' => 'sales', 'can_view' => true, 'can_create' => false]);

        $migration = require database_path('migrations/2026_12_04_200000_create_cash_register_sessions.php');
        $migration->down();
        $migration->up();

        $this->assertTrue($seller->fresh()->hasPermission('cash_register', 'create'));
        $this->assertTrue($seller->fresh()->hasPermission('cash_register', 'edit'));
        $this->assertFalse($viewer->fresh()->hasPermission('cash_register', 'create'));
        $this->assertSame(['Caisse 1'], CashRegister::where('shop_id', $this->shop->id)->pluck('name')->all());
    }
}
