<?php

namespace Tests\Feature\CashRegister;

use App\Models\Product;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Étape 3 de la caisse : on reste sur la caisse après la vente (monnaie à rendre,
 * ticket imprimé depuis la page), le ticket suit la largeur du rouleau de la boutique,
 * et le gérant a son rapport Z du jour.
 */
class CheckoutStage3Test extends TestCase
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
            'shop_id' => $this->shop->id, 'stock_quantity' => 20, 'track_stock' => true,
            'tax_rate' => 0, 'selling_price' => 10000,
        ]);
    }

    private function url(string $path, ?User $as = null): string
    {
        return '/' . ($as ?? $this->owner)->accountCode() . '/' . $path;
    }

    private function sell(array $payments, array $attrs = [], ?User $as = null)
    {
        $as ??= $this->owner;
        $this->atRegister($as, $this->shop);

        return $this->actingAs($as)->post($this->url('ventes', $as), array_merge([
            'shop_id' => $this->shop->id,
            'payment_method' => count($payments) > 1 ? 'multiple' : $payments[0]['method'],
            'amount_paid' => array_sum(array_column($payments, 'amount')),
            'payments' => $payments,
            'items' => [['product_id' => $this->chair->id, 'quantity' => 1, 'unit_price' => 10000]],
        ], $attrs));
    }

    private function cashier(): User
    {
        $cashier = User::factory()->create(['role' => 'cashier', 'shop_id' => $this->shop->id]);
        foreach (['sales' => [1, 1, 0, 0], 'cash_register' => [1, 1, 1, 0]] as $module => [$v, $c, $e, $d]) {
            $cashier->permissions()->create(['module' => $module, 'can_view' => $v, 'can_create' => $c, 'can_edit' => $e, 'can_delete' => $d]);
        }

        return $cashier->fresh();
    }

    public function test_a_checkout_sale_stays_on_the_checkout_with_the_change_to_give(): void
    {
        $response = $this->sell([['method' => 'cash', 'amount' => 15000]], ['pos' => true]);

        $sale = Sale::sole();
        $response->assertRedirect(route('sales.create', ['code_user' => $this->owner->accountCode()]));
        $response->assertSessionHas('lastSale', fn ($last) => $last['id'] === $sale->id
            && $last['change'] === 5000.0
            && $last['total'] === 10000.0
            && $last['ticket_number'] === $sale->ticket_number);
    }

    public function test_a_sale_from_elsewhere_still_opens_the_sale_page_and_prints(): void
    {
        $response = $this->sell([['method' => 'cash', 'amount' => 10000]]);

        $response->assertRedirect(route('sales.show', ['code_user' => $this->owner->accountCode(), 'sale' => Sale::sole()->id, 'print' => '1']));
        $response->assertSessionMissing('lastSale');
    }

    public function test_the_checkout_receives_the_shop_receipt_settings(): void
    {
        $this->shop->update(['receipt_width' => 58, 'receipt_auto_print' => false]);

        $this->actingAs($this->owner)->get($this->url('ventes/create'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('receipt.width', 58)
                ->where('receipt.auto_print', false));
    }

    public function test_the_printable_receipt_follows_the_roll_width_and_lists_each_payment(): void
    {
        $this->shop->update(['receipt_width' => 58]);
        $this->sell([['method' => 'wave', 'amount' => 4000], ['method' => 'cash', 'amount' => 7000]]);
        $sale = Sale::sole();

        $html = $this->actingAs($this->owner)->get($this->url("ventes/{$sale->id}/ticket-caisse"))
            ->assertOk()->getContent();

        $this->assertStringContainsString($sale->ticket_number, $html);
        $this->assertStringContainsString('size: 58mm auto', $html);
        $this->assertStringContainsString('Wave', $html);
        // Les espèces telles que remises (6 000 nettes + 1 000 rendus), pas la ligne nette.
        $this->assertStringContainsString('7 000,00', $html);
    }

    public function test_the_receipt_of_another_account_is_not_reachable(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        $sale = Sale::sole();

        $otherShop = Shop::factory()->create();
        $stranger = User::factory()->create(['role' => 'super_admin', 'shop_id' => $otherShop->id]);
        $otherShop->update(['user_id' => $stranger->id]);
        $this->subscribeOwnerOf($otherShop);

        $status = $this->actingAs($stranger)->get($this->url("ventes/{$sale->id}/ticket-caisse", $stranger))->getStatusCode();
        $this->assertContains($status, [403, 404]);
    }

    public function test_the_pdf_ticket_still_renders_on_a_58mm_roll(): void
    {
        $this->shop->update(['receipt_width' => 58]);
        $this->sell([['method' => 'cash', 'amount' => 10000]]);

        $this->actingAs($this->owner)->get($this->url('ventes/' . Sale::sole()->id . '/pdf'))
            ->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_settings_save_the_receipt_width_and_auto_print(): void
    {
        $this->actingAs($this->owner)->patch($this->url('parametres'), [
            'name' => $this->shop->name, 'currency' => 'XOF',
            'receipt_width' => 58, 'receipt_auto_print' => false,
        ])->assertSessionHasNoErrors();

        $this->assertSame(58, $this->shop->fresh()->receipt_width);
        $this->assertFalse($this->shop->fresh()->receipt_auto_print);

        $this->actingAs($this->owner)->patch($this->url('parametres'), [
            'name' => $this->shop->name, 'currency' => 'XOF', 'receipt_width' => 70,
        ])->assertSessionHasErrors('receipt_width');
    }

    public function test_the_z_report_adds_up_the_day_across_sessions_and_sales_outside_any(): void
    {
        // Une session d'hier ne compte pas.
        $this->travel(-1)->days();
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        RegisterSession::latest('id')->first()->update(['closed_at' => now(), 'expected_cash' => 10000, 'counted_cash' => 10000]);
        $this->travelBack();

        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        RegisterSession::latest('id')->first()->update(['closed_at' => now(), 'expected_cash' => 10000, 'counted_cash' => 9500]);

        // Le caissier, encore ouvert : compté dans le chiffre, pas dans l'écart.
        $cashier = $this->cashier();
        $this->sell([['method' => 'wave', 'amount' => 10000]], [], $cashier);

        // Une vente du jour sans session (API, appli) : dans le chiffre, dans aucun tiroir.
        Sale::create([
            'shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'sale_date' => now(),
            'payment_method' => 'cash', 'status' => 'completed', 'subtotal' => 3000, 'tax_amount' => 0,
            'discount_amount' => 0, 'total' => 3000, 'amount_paid' => 3000, 'change_amount' => 0,
            'remaining_amount' => 0, 'register_session_id' => null,
        ]);

        $this->actingAs($this->owner)->get($this->url('caisse/rapport-z'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('CashRegisters/ZReport')
                ->has('sessions', 2)
                ->where('totals.sales_count', 2)
                ->where('totals.revenue', 20000)
                ->where('totals.by_method.cash', 10000)
                ->where('totals.by_method.wave', 10000)
                ->where('totals.difference', -500)
                ->where('totals.open_sessions', 1)
                ->where('outside.count', 1)
                ->where('outside.revenue', 3000));
    }

    public function test_a_cashier_sees_neither_the_z_report_nor_the_sessions_of_others(): void
    {
        $this->sell([['method' => 'cash', 'amount' => 10000]]);
        $ownerSession = RegisterSession::latest('id')->first();

        $cashier = $this->cashier();
        $this->atRegister($cashier, $this->shop);
        $mine = RegisterSession::openFor($cashier);

        $this->actingAs($cashier)->get($this->url('caisse/rapport-z', $cashier))->assertForbidden();
        $this->actingAs($cashier)->get($this->url("caisse/sessions/{$ownerSession->id}", $cashier))->assertForbidden();
        $this->actingAs($cashier)->get($this->url("caisse/sessions/{$mine->id}", $cashier))->assertOk();
        $this->actingAs($cashier)->get($this->url('caisse/sessions', $cashier))
            ->assertInertia(fn (Assert $page) => $page
                ->has('sessions.data', 1)
                ->where('sessions.data.0.id', $mine->id));
    }
}
