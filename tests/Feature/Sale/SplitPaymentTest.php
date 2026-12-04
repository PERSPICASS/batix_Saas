<?php

namespace Tests\Feature\Sale;

use App\Models\Customer;
use App\Models\CustomerCredit;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * La caisse encaisse une vente en plusieurs moyens (espèces + Wave…). Chaque moyen
 * devient une ligne de `sale_payments`, nette de la monnaie rendue : c'est ce que la
 * clôture de caisse comptera.
 */
class SplitPaymentTest extends TestCase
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
            'shop_id' => $this->shop->id, 'stock_quantity' => 10, 'track_stock' => true,
            'tax_rate' => 0, 'selling_price' => 75000,
        ]);
    }

    private function sell(array $payments, array $attrs = [])
    {
        $this->atRegister($this->owner, $this->shop->id);
        return $this->actingAs($this->owner)->post("/{$this->owner->code_user}/ventes", array_merge([
            'shop_id' => $this->shop->id,
            'payment_method' => 'cash',
            'amount_paid' => array_sum(array_column($payments, 'amount')),
            'payments' => $payments,
            'items' => [['product_id' => $this->chair->id, 'quantity' => 1, 'unit_price' => 75000]],
        ], $attrs));
    }

    private function lines(Sale $sale): array
    {
        return $sale->payments()->orderBy('id')->get()
            ->map(fn ($p) => [$p->method, (float) $p->amount])->all();
    }

    public function test_cash_and_wave_split_the_sale_and_change_comes_out_of_the_cash(): void
    {
        $this->sell([
            ['method' => 'wave', 'amount' => 50000],
            ['method' => 'cash', 'amount' => 30000],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $sale = Sale::latest('id')->firstOrFail();
        $this->assertSame('multiple', $sale->payment_method);
        $this->assertEquals(80000, (float) $sale->amount_paid);
        $this->assertEquals(5000, (float) $sale->change_amount);
        $this->assertSame('completed', $sale->status);
        $this->assertSame([['cash', 25000.0], ['wave', 50000.0]], $this->lines($sale));
    }

    public function test_a_single_operator_names_the_sale(): void
    {
        $this->sell([['method' => 'orange_money', 'amount' => 75000]])->assertSessionHasNoErrors();

        $sale = Sale::latest('id')->firstOrFail();
        $this->assertSame('orange_money', $sale->payment_method);
        $this->assertSame([['orange_money', 75000.0]], $this->lines($sale));
    }

    public function test_two_cash_lines_merge_into_one(): void
    {
        $this->sell([
            ['method' => 'cash', 'amount' => 50000],
            ['method' => 'cash', 'amount' => 30000],
        ])->assertSessionHasNoErrors();

        $sale = Sale::latest('id')->firstOrFail();
        $this->assertSame('cash', $sale->payment_method);
        $this->assertSame([['cash', 75000.0]], $this->lines($sale));
    }

    /** On ne rend pas 5 000 F par Wave : le surplus d'un moyen électronique est refusé. */
    public function test_a_non_cash_overpayment_is_refused(): void
    {
        $this->sell([['method' => 'wave', 'amount' => 80000]])->assertSessionHasErrors('payments');

        $this->assertSame(0, Sale::count());
        $this->assertSame(10.0, $this->chair->fresh()->stock_quantity);
    }

    public function test_an_unpaid_balance_is_a_credit_sale_with_the_deposit_recorded(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);

        $this->sell([['method' => 'mtn_momo', 'amount' => 20000]], ['customer_id' => $customer->id])
            ->assertSessionHasNoErrors();

        $sale = Sale::latest('id')->firstOrFail();
        $this->assertSame('credit', $sale->payment_method);
        $this->assertSame('pending', $sale->status);
        $this->assertEquals(55000, (float) $sale->remaining_amount);
        $this->assertSame([['mtn_momo', 20000.0]], $this->lines($sale));
    }

    /** L'avoir paie sans être de l'argent remis : il reste au registre des avoirs. */
    public function test_store_credit_completes_the_payment_without_a_payment_line(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        CustomerCredit::create(['shop_id' => $this->shop->id, 'customer_id' => $customer->id, 'amount' => 25000, 'type' => 'return']);

        $this->sell([['method' => 'cash', 'amount' => 50000]], [
            'customer_id' => $customer->id,
            'store_credit_used' => 25000,
        ])->assertSessionHasNoErrors();

        $sale = Sale::latest('id')->firstOrFail();
        $this->assertSame('cash', $sale->payment_method);
        $this->assertSame('completed', $sale->status);
        $this->assertEquals(0, (float) $sale->change_amount);
        $this->assertSame([['cash', 50000.0]], $this->lines($sale));
        $this->assertEquals(0, $customer->creditBalance());
    }

    public function test_an_unknown_method_is_refused(): void
    {
        $this->sell([['method' => 'bitcoin', 'amount' => 75000]])->assertSessionHasErrors('payments.0.method');
    }

    /** Ancien format (API, file hors ligne d'avant la mise à jour) : une ligne déduite. */
    public function test_the_legacy_single_method_payload_still_records_its_payment(): void
    {
        $this->atRegister($this->owner, $this->shop->id);
        $this->actingAs($this->owner)->post("/{$this->owner->code_user}/ventes", [
            'shop_id' => $this->shop->id,
            'payment_method' => 'card',
            'amount_paid' => 75000,
            'items' => [['product_id' => $this->chair->id, 'quantity' => 1, 'unit_price' => 75000]],
        ])->assertSessionHasNoErrors();

        $sale = Sale::latest('id')->firstOrFail();
        $this->assertSame('card', $sale->payment_method);
        $this->assertSame([['card', 75000.0]], $this->lines($sale));
    }

    public function test_repaying_a_credit_adds_a_payment_line(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->sell([['method' => 'cash', 'amount' => 25000]], ['customer_id' => $customer->id]);
        $sale = Sale::latest('id')->firstOrFail();

        $this->actingAs($this->owner)->post("/{$this->owner->code_user}/ventes/{$sale->id}/pay-credit", [
            'payment_amount' => 50000,
            'payment_method' => 'wave',
        ])->assertSessionHasNoErrors();

        $this->assertSame([['cash', 25000.0], ['wave', 50000.0]], $this->lines($sale));
        $this->assertSame('credit_repayment', $sale->payments()->latest('id')->first()->kind);
        $this->assertSame('completed', $sale->fresh()->status);
    }

    public function test_repaying_from_the_credits_page_adds_a_payment_line(): void
    {
        $customer = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->sell([['method' => 'cash', 'amount' => 25000]], ['customer_id' => $customer->id]);
        $sale = Sale::latest('id')->firstOrFail();

        $this->actingAs($this->owner)->post("/{$this->owner->code_user}/creances/{$sale->id}/payer", [
            'amount' => 10000,
            'payment_method' => 'moov_money',
        ])->assertSessionHasNoErrors();

        $this->assertSame([['cash', 25000.0], ['moov_money', 10000.0]], $this->lines($sale));
        $this->assertEquals(40000, (float) $sale->fresh()->remaining_amount);
    }
}
