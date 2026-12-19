<?php

namespace Tests\Feature\Shop;

use App\Models\Purchase;
use App\Models\RecurringInvoice;
use App\Models\Shop;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Ce que les écrans affirment : compteurs de toute la liste, tendances, libellés selon le pays. */
class ScreenLabelsTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shop = Shop::factory()->create(['currency' => 'XOF', 'name' => 'QUINCAPLUS']);
        $this->owner = User::factory()->create(['role' => 'super_admin', 'shop_id' => $this->shop->id]);
        $this->shop->update(['user_id' => $this->owner->id]);
        $this->subscribeOwnerOf($this->shop);
    }

    private function purchases(Shop $shop, string $status, int $count, float $total): void
    {
        $supplier = Supplier::create(['name' => 'ACME']);
        foreach (range(1, $count) as $i) {
            Purchase::forceCreate([
                'shop_id' => $shop->id, 'supplier_id' => $supplier->id, 'user_id' => $this->owner->id,
                'reference' => "{$status}-{$shop->id}-{$i}", 'status' => $status, 'order_date' => now(),
                'subtotal' => $total, 'total' => $total, 'currency' => 'XOF',
            ]);
        }
    }

    public function test_purchase_counters_cover_every_page_and_only_this_shop(): void
    {
        $this->purchases($this->shop, 'draft', 18, 100);
        $this->purchases($this->shop, 'partial', 2, 1000);
        $this->purchases($this->shop, 'received', 1, 5000);
        $this->purchases($this->shop, 'cancelled', 1, 99999);
        $this->purchases(Shop::factory()->create(), 'draft', 3, 100);

        $this->actingAs($this->owner)->withSession(['active_shop_id' => $this->shop->id])
            ->get("/{$this->owner->code_user}/purchases?status=received")
            ->assertInertia(fn (Assert $page) => $page
                ->has('purchases.data', 1)
                ->where('stats.total', 22)
                ->where('stats.draft', 18)
                ->where('stats.pending', 2)
                ->where('stats.received', 1)
                ->where('stats.total_value', fn ($value) => (float) $value === 8800.0));
    }

    public function test_the_dashboard_shows_no_trend_without_a_base_and_names_the_alerts_shop(): void
    {
        $this->actingAs($this->owner)->withSession(['active_shop_id' => $this->shop->id])
            ->get("/{$this->owner->code_user}/dashboard")
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.salesTrend', null)
                ->where('stats.alertShop', 'QUINCAPLUS'));
    }

    public function test_analytics_serves_the_co_manager_and_starts_at_the_first_shop(): void
    {
        Shop::whereKey($this->shop->id)->update(['created_at' => '2025-03-01 10:00:00']);
        $coManager = User::factory()->create(['role' => 'admin', 'shop_id' => $this->shop->id]);

        $this->actingAs($coManager)->get(route('analytics.index', ['code_user' => $this->owner->code_user]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('firstYear', 2025)
                ->where('kpis.revenue.growth', null)
                ->where('comparisonData.totals.sales.growth', null)
                ->has('shopPerformance', 1)
                // La liste partagée du menu, pas une version réduite qui l'écraserait.
                ->where('shops.0.is_active', true));

        $this->get(route('users.create', ['code_user' => $this->owner->code_user]))
            ->assertInertia(fn (Assert $page) => $page->where('shops.0.is_active', true));
    }

    public function test_the_interface_language_reaches_the_server_render(): void
    {
        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('uiLocale', 'fr'));
        $this->withUnencryptedCookie('locale', 'en')->get('/login')
            ->assertInertia(fn (Assert $page) => $page->where('uiLocale', 'en'));
    }

    public function test_the_tax_number_is_called_ncc_in_ivory_coast_only(): void
    {
        app()->setLocale('fr');

        $this->assertSame('NCC', (new Shop(['country' => "Côte d'Ivoire"]))->taxIdLabel());
        $this->assertSame('N° fiscal', (new Shop(['country' => 'Cameroun']))->taxIdLabel());
    }

    public function test_a_stopped_cycle_is_paused_or_ended(): void
    {
        $status = fn (array $attributes) => (new RecurringInvoice($attributes))->status;

        $this->assertSame('active', $status(['is_active' => true]));
        $this->assertSame('inactive', $status(['is_active' => false]));
        // Le jour de fin compte encore.
        $this->assertSame('inactive', $status(['is_active' => false, 'end_date' => today()]));
        $this->assertSame('ended', $status(['is_active' => false, 'end_date' => today()->subDay()]));
    }

    public function test_amounts_drop_useless_decimals_and_put_the_symbol_last(): void
    {
        $this->assertSame('24 350 FCFA', format_currency(24350, 'XOF'));
        $this->assertSame('24 350,50 FCFA', format_currency(24350.5, 'XAF'));
        $this->assertSame('12 €', format_currency(12, 'EUR'));
        $this->assertSame('0', format_amount(-0.001));
    }
}
