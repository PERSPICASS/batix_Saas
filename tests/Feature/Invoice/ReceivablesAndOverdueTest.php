<?php

namespace Tests\Feature\Invoice;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Quote;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Production audit of 2026-12-19: overdue invoices, one debt on every screen, numbering, customers. */
class ReceivablesAndOverdueTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->shop, $this->owner, $this->customer] = $this->account();
    }

    private function account(): array
    {
        $shop = Shop::factory()->create();
        $owner = User::factory()->create(['role' => 'super_admin', 'shop_id' => $shop->id]);
        $shop->update(['user_id' => $owner->id]);
        $this->subscribeOwnerOf($shop);

        return [$shop, $owner, Customer::factory()->create(['shop_id' => $shop->id])];
    }

    private function invoice(array $attrs = [], ?Shop $shop = null, ?Customer $customer = null): Invoice
    {
        $invoice = Invoice::create($attrs + [
            'shop_id' => ($shop ?? $this->shop)->id, 'customer_id' => ($customer ?? $this->customer)->id,
            'user_id' => ($shop ?? $this->shop)->user_id, 'invoice_date' => now()->toDateString(), 'status' => 'sent',
            'subtotal' => 1000, 'tax_amount' => 0, 'total' => 1000,
        ]);
        $invoice->items()->create(['product_name' => 'Ciment', 'quantity' => 10, 'unit_price' => 100, 'tax_rate' => 0, 'total' => 1000]);

        return $invoice->fresh();
    }

    private function props(string $path): array
    {
        return $this->actingAs($this->owner)->get("/{$this->owner->code_user}/{$path}")->assertOk()->viewData('page')['props'];
    }

    private function form(array $attrs = []): array
    {
        return $attrs + [
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'invoice_date' => now()->toDateString(), 'status' => 'sent',
            'items' => [['product_name' => 'Ciment', 'quantity' => 1, 'unit_price' => 1000]],
        ];
    }

    public function test_an_invoice_cannot_be_created_already_paid_or_cancelled(): void
    {
        foreach (['paid', 'cancelled'] as $status) {
            $this->actingAs($this->owner)->post("/{$this->owner->code_user}/factures", $this->form(['status' => $status]))
                ->assertSessionHasErrors('status');
        }
        $this->assertSame(0, Invoice::count());
    }

    public function test_marking_as_paid_requires_a_payment_method(): void
    {
        $invoice = $this->invoice();
        $url = "/{$this->owner->code_user}/factures/{$invoice->id}/statut";

        $this->actingAs($this->owner)->post($url, ['status' => 'paid'])->assertSessionHasErrors('payment_method');
        $this->assertSame('sent', $invoice->fresh()->status);

        $this->actingAs($this->owner)->post($url, ['status' => 'paid', 'payment_method' => 'cash'])->assertSessionHasNoErrors();
        $this->assertSame('paid', $invoice->fresh()->status);
    }

    public function test_an_invoice_issued_without_a_due_date_gets_one_but_a_draft_does_not(): void
    {
        $this->assertNull($this->invoice(['status' => 'draft'])->due_date);

        $this->actingAs($this->owner)->post("/{$this->owner->code_user}/factures", $this->form())->assertSessionHasNoErrors();
        $this->assertSame(now()->addDays(30)->toDateString(), Invoice::latest('id')->first()->due_date->toDateString());
    }

    public function test_overdue_is_counted_and_filtered_with_or_without_a_due_date(): void
    {
        $late = $this->invoice(['invoice_date' => now()->subDays(20)->toDateString(), 'due_date' => now()->subDay()->toDateString()]);
        $today = $this->invoice(['due_date' => now()->toDateString()]);
        // Issued before a due date was mandatory: judged on the default delay.
        $undated = $this->invoice(['invoice_date' => now()->subDays(31)->toDateString()]);
        $recentUndated = $this->invoice(['invoice_date' => now()->subDays(30)->toDateString()]);
        Invoice::whereKey([$undated->id, $recentUndated->id])->toBase()->update(['due_date' => null]);
        $paid = $this->invoice(['due_date' => now()->subDay()->toDateString(), 'status' => 'paid']);

        $expected = [$late->id, $undated->id];
        $this->assertEqualsCanonicalizing($expected, Invoice::overdue()->pluck('id')->all());
        $this->assertEqualsCanonicalizing($expected, Invoice::all()->where('is_overdue', true)->pluck('id')->all());

        $props = $this->props('factures?status=overdue');
        $this->assertSame(2, $props['stats']['overdue']);
        $this->assertSame(5, $props['stats']['total']);
        $this->assertEqualsCanonicalizing($expected, array_column($props['invoices']['data'], 'id'));
        $this->assertNotContains($today->id, $expected);
        $this->assertNotContains($paid->id, $expected);
    }

    public function test_the_same_debt_shows_on_my_shops_receivables_and_the_customer(): void
    {
        $invoice = $this->invoice(['due_date' => now()->subDay()->toDateString()]);
        $this->actingAs($this->owner)->post("/{$this->owner->code_user}/factures/{$invoice->id}/avoir", [
            'reason' => 'Retour', 'items' => [['invoice_item_id' => $invoice->items->first()->id, 'quantity' => 2]],
        ])->assertSessionHasNoErrors();
        $this->invoice(['status' => 'draft']);
        $this->invoice(['status' => 'paid']);
        Sale::create([
            'ticket_number' => 'T-1', 'sale_date' => now(), 'payment_method' => 'credit', 'subtotal' => 500, 'tax_amount' => 0, 'discount_amount' => 0,
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'user_id' => $this->owner->id, 'status' => 'pending',
            'total' => 500, 'amount_paid' => 200, 'remaining_amount' => 300,
        ]);
        // Another account's debt must never leak in.
        [$otherShop, , $otherCustomer] = $this->account();
        $this->invoice([], $otherShop, $otherCustomer);

        // 1 000 - 200 credited + 300 left on the sale.
        $this->assertEquals(1100, $this->props('mes-boutiques')['rows'][0]['figures']['receivables']);

        $credits = $this->props('creances');
        $this->assertEquals(1100, $credits['kpis']['total_remaining']);
        $this->assertEquals(800, $credits['kpis']['overdue_remaining']);
        $this->assertSame(2, $credits['kpis']['total_count']);
        $this->assertSame([$invoice->id], array_column($credits['invoices']['data'], 'id'));
        $this->assertEquals(800, $credits['invoices']['data'][0]['remaining_amount']);

        $customer = $this->props('clients')['customers']['data'][0];
        $this->assertEquals(1100, $customer['amount_due']);
        // Sale 500 + invoices 1 000 (sent) and 1 000 (paid) - credit note 200.
        $this->assertEquals(2300, $customer['total_purchases']);

        $csv = $this->actingAs($this->owner)->get("/{$this->owner->code_user}/creances/export")->streamedContent();
        $this->assertStringContainsString($invoice->invoice_number, $csv);
    }

    public function test_the_receivables_filters_apply_to_invoices(): void
    {
        $late = $this->invoice(['due_date' => now()->subDay()->toDateString()]);
        $soon = $this->invoice(['due_date' => now()->addDays(3)->toDateString()]);

        $this->assertSame([$late->id], array_column($this->props('creances?status=overdue')['invoices']['data'], 'id'));
        $this->assertSame([$soon->id], array_column($this->props('creances?status=due_soon')['invoices']['data'], 'id'));
        $this->assertSame([], $this->props('creances?search=introuvable')['invoices']['data']);
    }

    public function test_the_shops_invoice_prefix_is_used(): void
    {
        $month = now()->format('Ym');
        foreach (['FAC' => 'FAC-', 'FAC-' => 'FAC-', '' => 'INV-'] as $setting => $prefix) {
            Invoice::withTrashed()->forceDelete();
            $this->shop->update(['invoice_prefix' => $setting]);
            $this->assertSame("{$prefix}{$month}0001", $this->invoice()->invoice_number);
            $this->assertSame("{$prefix}{$month}0002", $this->invoice()->invoice_number);
        }
    }

    public function test_a_quote_converts_into_a_single_invoice_until_it_is_cancelled(): void
    {
        $quote = Quote::create([
            'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'user_id' => $this->owner->id, 'quote_number' => 'QTE-1',
            'status' => 'accepted', 'quote_date' => now(), 'expiry_date' => now()->addDays(5), 'subtotal' => 1000, 'tax_amount' => 0, 'total' => 1000,
        ]);
        $url = "/{$this->owner->code_user}/devis/{$quote->id}/convertir-facture";

        $this->actingAs($this->owner)->post($url)->assertSessionHas('success');
        $first = Invoice::sole();
        $this->actingAs($this->owner)->post($url)->assertRedirect(route('invoices.show', ['code_user' => $this->owner->code_user, 'invoice' => $first->id]))->assertSessionHas('info');
        $this->assertSame(1, Invoice::count());
        $this->assertSame($first->id, $this->props("devis/{$quote->id}")['invoice']['id']);

        $first->update(['status' => 'cancelled']);
        $this->actingAs($this->owner)->post($url)->assertSessionHas('success');
        $this->assertSame(2, Invoice::count());
    }

    public function test_an_unanswered_quote_past_its_date_counts_as_expired(): void
    {
        foreach ([['draft', -1], ['sent', -1], ['sent', 0], ['draft', 5], ['accepted', -1]] as $i => [$status, $days]) {
            Quote::create([
                'shop_id' => $this->shop->id, 'customer_id' => $this->customer->id, 'user_id' => $this->owner->id, 'quote_number' => "QTE-{$i}",
                'status' => $status, 'quote_date' => now()->subDays(9), 'expiry_date' => now()->addDays($days)->toDateString(),
                'subtotal' => 1, 'tax_amount' => 0, 'total' => 1,
            ]);
        }
        $this->withSession(['active_shop_id' => $this->shop->id]);
        $props = $this->props('devis?status=expired');

        $this->assertEquals(['total' => 5, 'pending' => 2, 'accepted' => 1, 'expired' => 2], $props['stats']);
        $this->assertCount(2, $props['quotes']['data']);
        $this->assertTrue($props['quotes']['data'][0]['is_expired']);
    }

    public function test_a_customer_with_documents_cannot_be_deleted(): void
    {
        $invoice = $this->invoice();
        $this->actingAs($this->owner)->delete("/{$this->owner->code_user}/clients/{$this->customer->id}")->assertSessionHas('error');
        $this->assertModelExists($this->customer);
        $this->assertModelExists($invoice);

        $unused = Customer::factory()->create(['shop_id' => $this->shop->id]);
        $this->actingAs($this->owner)->delete("/{$this->owner->code_user}/clients/{$unused->id}")->assertSessionHas('success');
        $this->assertModelMissing($unused);
    }
}
