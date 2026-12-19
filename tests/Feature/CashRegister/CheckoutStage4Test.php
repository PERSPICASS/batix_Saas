<?php

namespace Tests\Feature\CashRegister;

use App\Models\Customer;
use App\Models\CustomerCredit;
use App\Models\Product;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Étape 4 de la caisse : référence mobile money rapprochée à la clôture, billetage,
 * retour depuis la caisse, remise par ligne plafonnée pour les caissiers.
 */
class CheckoutStage4Test extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private Product $chair;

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
    }

    private function url(string $path, ?User $as = null): string
    {
        return '/' . ($as ?? $this->owner)->accountCode() . '/' . $path;
    }

    private function sell(array $payments, array $attrs = [], ?User $as = null, int $qty = 1, float $price = 10000)
    {
        $as ??= $this->owner;
        $this->atRegister($as, $this->shop);

        return $this->actingAs($as)->post($this->url('ventes', $as), array_merge([
            'shop_id' => $this->shop->id,
            'payment_method' => count($payments) > 1 ? 'multiple' : $payments[0]['method'],
            'amount_paid' => array_sum(array_column($payments, 'amount')),
            'payments' => $payments,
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

    // --- Référence mobile money ---------------------------------------------------

    /** Deux paiements Wave dans la même vente : deux lignes, chacune sa référence. */
    public function test_each_mobile_money_payment_keeps_its_own_line_and_reference(): void
    {
        $this->sell([
            ['method' => 'wave', 'amount' => 4000, 'reference' => ' ab-123 '],
            ['method' => 'wave', 'amount' => 3000, 'reference' => 'CD-456'],
            ['method' => 'cash', 'amount' => 3000, 'reference' => 'ignored'],
        ])->assertSessionHasNoErrors();

        $lines = Sale::sole()->payments()->orderBy('id')->get(['method', 'amount', 'reference'])
            ->map(fn ($p) => [$p->method, (float) $p->amount, $p->reference])->all();

        $this->assertSame([['cash', 3000.0, null], ['wave', 4000.0, 'AB-123'], ['wave', 3000.0, 'CD-456']], $lines);
    }

    public function test_the_closing_flags_missing_and_duplicate_references(): void
    {
        $this->sell([['method' => 'orange_money', 'amount' => 10000, 'reference' => 'OM1']]);
        $this->sell([['method' => 'orange_money', 'amount' => 10000, 'reference' => 'om1']]);   // même transaction
        $this->sell([['method' => 'wave', 'amount' => 10000]]);                                   // sans référence
        $this->sell([['method' => 'mtn_momo', 'amount' => 10000, 'reference' => 'OM1']]);         // autre opérateur : pas un doublon

        $check = RegisterSession::openFor($this->owner)->mobileMoneyCheck();

        $this->assertSame(1, $check['missing']);
        $this->assertSame(2, $check['duplicates']);
        $flags = collect($check['payments'])->map(fn ($p) => [$p['method'], $p['missing'], $p['duplicate']])->all();
        $this->assertSame([
            ['orange_money', false, true], ['orange_money', false, true], ['wave', true, false], ['mtn_momo', false, false],
        ], $flags);
    }

    // --- Billetage ----------------------------------------------------------------

    public function test_closing_by_denomination_computes_the_counted_cash(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        $session = RegisterSession::openFor($this->owner);

        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/cloture"), [
            'closing_notes' => 'Manque 500', 'counted_cash' => 1,   // ignoré : le billetage fait foi
            'counted_breakdown' => ['5000' => 1, '2000' => 2, '500' => 1, '25' => 0],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $session->refresh();
        $this->assertSame(9500.0, (float) $session->counted_cash);
        $this->assertSame(['5000' => 1, '2000' => 2, '500' => 1], array_map('intval', array_combine(array_map('strval', array_keys($session->counted_breakdown)), $session->counted_breakdown)));
    }

    public function test_a_bogus_denomination_is_refused(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        $session = RegisterSession::openFor($this->owner);

        $this->actingAs($this->owner)->post($this->url("caisse/sessions/{$session->id}/cloture"), [
            'counted_breakdown' => ['abc' => 3],
        ])->assertSessionHasErrors('counted_breakdown');

        $this->assertTrue($session->fresh()->isOpen());
    }

    // --- Remise par ligne ---------------------------------------------------------

    public function test_a_cashier_cannot_go_below_the_discount_cap(): void
    {
        $this->shop->update(['max_cashier_discount' => 10]);
        $cashier = $this->cashier();

        $this->sell([['method' => 'cash', 'amount' => 8500]], [], $cashier, 1, 8500)
            ->assertSessionHasErrors('items.0.unit_price');
        $this->assertSame(0, Sale::count());

        $this->sell([['method' => 'cash', 'amount' => 9000]], [], $cashier, 1, 9000)->assertSessionHasNoErrors();
        $this->assertSame(10000.0, (float) Sale::sole()->items()->sole()->list_price);
    }

    public function test_the_overall_discount_cannot_get_around_the_cap(): void
    {
        $this->shop->update(['max_cashier_discount' => 10]);

        $this->sell([['method' => 'cash', 'amount' => 8000]], ['discount_amount' => 2000], $this->cashier())
            ->assertSessionHasErrors('discount_amount');
        $this->assertSame(0, Sale::count());
    }

    public function test_managers_and_shops_without_a_cap_stay_free(): void
    {
        $this->shop->update(['max_cashier_discount' => 10]);
        $manager = $this->user('manager', ['sales' => [1, 1, 1, 1], 'cash_register' => [1, 1, 1, 1]]);
        $this->sell([['method' => 'cash', 'amount' => 5000]], [], $manager, 1, 5000)->assertSessionHasNoErrors();

        $this->shop->update(['max_cashier_discount' => null]);
        $this->sell([['method' => 'cash', 'amount' => 5000]], [], $this->cashier(), 1, 5000)->assertSessionHasNoErrors();

        $this->assertSame(2, Sale::count());
    }

    public function test_an_undiscounted_line_records_no_list_price(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]]);

        $this->assertNull(Sale::sole()->items()->sole()->list_price);
    }

    public function test_settings_save_the_cap_and_refuse_over_a_hundred(): void
    {
        $this->actingAs($this->owner)->patch($this->url('parametres'), [
            'name' => $this->shop->name, 'currency' => 'XOF', 'max_cashier_discount' => 12.5,
        ])->assertSessionHasNoErrors();
        $this->assertSame('12.50', (string) $this->shop->fresh()->max_cashier_discount);

        $this->actingAs($this->owner)->patch($this->url('parametres'), [
            'name' => $this->shop->name, 'currency' => 'XOF', 'max_cashier_discount' => 150,
        ])->assertSessionHasErrors('max_cashier_discount');
    }

    // --- Retour depuis la caisse --------------------------------------------------

    public function test_the_checkout_finds_a_ticket_of_the_active_shop_with_what_is_left_to_return(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 30000]], [], null, 3);
        $sale = Sale::sole();

        $this->actingAs($this->owner)->getJson($this->url('caisse/retour') . '?ticket=' . strtolower($sale->ticket_number))
            ->assertOk()
            ->assertJsonPath('sale.id', $sale->id)
            ->assertJsonPath('sale.items.0.returnable', 3);

        $this->actingAs($this->owner)->getJson($this->url('caisse/retour') . '?ticket=NOPE')->assertNotFound();
    }

    public function test_a_ticket_of_another_account_is_not_found(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        $ticket = Sale::sole()->ticket_number;

        $otherShop = Shop::factory()->create();
        $stranger = User::factory()->create(['role' => 'super_admin', 'shop_id' => $otherShop->id]);
        $otherShop->update(['user_id' => $stranger->id]);
        $this->subscribeOwnerOf($otherShop);

        $status = $this->actingAs($stranger)->getJson($this->url('caisse/retour', $stranger) . '?ticket=' . $ticket)->getStatusCode();
        $this->assertContains($status, [403, 404]);
    }

    public function test_a_cash_refund_at_the_checkout_comes_out_of_the_session_drawer(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 30000]], [], null, 3);
        $sale = Sale::sole();
        $item = $sale->items()->sole();
        $session = RegisterSession::openFor($this->owner);

        $this->actingAs($this->owner)->post($this->url("caisse/retour/{$sale->id}"), [
            'refund_method' => 'cash',
            'lines' => [['sale_item_id' => $item->id, 'quantity' => 2, 'reason' => 'defective']],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $return = SaleReturn::sole();
        $this->assertSame($session->id, $return->register_session_id);
        $this->assertSame(20000.0, (float) $return->refund_cash);
        $this->assertSame(10000.0, $session->fresh()->expectedCash());   // 0 + 30 000 − 20 000
    }

    public function test_a_cash_refund_needs_an_open_register(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        $sale = Sale::sole();
        RegisterSession::openFor($this->owner)->update(['closed_at' => now(), 'expected_cash' => 10000, 'counted_cash' => 10000]);

        $this->actingAs($this->owner)->post($this->url("caisse/retour/{$sale->id}"), [
            'refund_method' => 'cash',
            'lines' => [['sale_item_id' => $sale->items()->sole()->id, 'quantity' => 1, 'reason' => 'defective']],
        ])->assertSessionHasErrors('register_session');

        $this->assertSame(0, SaleReturn::count());
    }

    public function test_store_credit_needs_a_customer_and_lands_on_their_balance(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        $anonymous = Sale::sole();
        $this->actingAs($this->owner)->post($this->url("caisse/retour/{$anonymous->id}"), [
            'refund_method' => 'store_credit',
            'lines' => [['sale_item_id' => $anonymous->items()->sole()->id, 'quantity' => 1, 'reason' => 'other']],
        ])->assertSessionHasErrors('refund_method');

        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->sell([['method' => 'cash', 'amount' => 10000]], ['customer_id' => $customer->id]);
        $sale = Sale::latest('id')->first();
        $this->actingAs($this->owner)->post($this->url("caisse/retour/{$sale->id}"), [
            'refund_method' => 'store_credit',
            'lines' => [['sale_item_id' => $sale->items()->sole()->id, 'quantity' => 1, 'reason' => 'other']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(10000.0, (float) CustomerCredit::where('customer_id', $customer->id)->sum('amount'));
    }

    /** Une ligne de trop annule tout : aucun retour à moitié enregistré. */
    public function test_a_return_over_what_was_sold_writes_nothing(): void
    {
        $other = Product::factory()->create(['shop_id' => $this->shop->id, 'stock_quantity' => 10, 'track_stock' => true, 'tax_rate' => 0, 'selling_price' => 5000]);
        $this->atRegister($this->owner, $this->shop);
        $this->actingAs($this->owner)->post($this->url('ventes'), [
            'shop_id' => $this->shop->id, 'payment_method' => 'cash', 'amount_paid' => 15000,
            'payments' => [['method' => 'cash', 'amount' => 15000]],
            'items' => [
                ['product_id' => $this->chair->id, 'quantity' => 1, 'unit_price' => 10000],
                ['product_id' => $other->id, 'quantity' => 1, 'unit_price' => 5000],
            ],
        ])->assertSessionHasNoErrors();
        $sale = Sale::sole();
        [$a, $b] = $sale->items()->orderBy('id')->get()->all();

        $this->actingAs($this->owner)->post($this->url("caisse/retour/{$sale->id}"), [
            'refund_method' => 'cash',
            'lines' => [
                ['sale_item_id' => $a->id, 'quantity' => 1, 'reason' => 'defective'],
                ['sale_item_id' => $b->id, 'quantity' => 2, 'reason' => 'defective'],
            ],
        ])->assertSessionHasErrors();

        $this->assertSame(0, SaleReturn::count());
        $this->assertSame(15000.0, (float) $sale->fresh()->total);
    }
}
