<?php

namespace Tests\Feature\Shop;

use App\Models\Customer;
use App\Models\Depot;
use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use App\Support\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Audit of 2026-12-19, batch 2: the SQL stock totals must say exactly what Product says. */
class ShopStockStatsTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::factory()->create();
        $this->owner = User::factory()->create(['role' => 'super_admin', 'shop_id' => $this->shop->id]);
        $this->shop->update(['user_id' => $this->owner->id]);
        $this->subscribeOwnerOf($this->shop);
    }

    private function product(array $attrs, array $depotQuantities = [], ?Shop $shop = null): Product
    {
        $product = Product::factory()->create($attrs + ['shop_id' => ($shop ?? $this->shop)->id]);
        foreach ($depotQuantities as $i => $quantity) {
            $depot = Depot::firstOrCreate(
                ['code_user' => $this->owner->code_user, 'name' => "Dépôt $i"],
                ['user_id' => $this->owner->id, 'is_active' => true],
            );
            $depot->depotProducts()->create(['product_id' => $product->id, 'quantity' => $quantity]);
        }

        return $product;
    }

    public function test_the_sql_totals_match_the_product_definitions(): void
    {
        $base = ['track_stock' => true, 'min_stock_alert' => 5];
        // Two depots, a rounded decimal quantity, and a weighted average that wins over the price.
        $parent = $this->product($base + ['unit' => 'kg', 'stock_quantity' => 2.335, 'purchase_price' => 100, 'average_cost' => 33.33], [1.5, 2.111]);
        // No average cost: the purchase price is used. Exactly on the threshold: low.
        $this->product($base + ['stock_quantity' => 5, 'purchase_price' => 12.35, 'average_cost' => null]);
        // No cost at all, just above the threshold; then an untracked product: neither is low.
        $this->product(['track_stock' => true, 'min_stock_alert' => 5, 'stock_quantity' => 6, 'purchase_price' => 0, 'average_cost' => null]);
        $this->product(['track_stock' => false, 'min_stock_alert' => 5, 'stock_quantity' => 0, 'purchase_price' => 10, 'average_cost' => null]);
        // An average cost of zero is a cost, not a missing one.
        $this->product($base + ['stock_quantity' => 8, 'purchase_price' => 50, 'average_cost' => 0]);
        // A variation never counts, nor does what it holds in a depot.
        $this->product($base + ['parent_id' => $parent->id, 'stock_quantity' => 1, 'purchase_price' => 999, 'average_cost' => 999], [4]);
        // Another shop, in the same depot.
        $other = Shop::factory()->create(['user_id' => $this->owner->id]);
        $this->product($base + ['stock_quantity' => 3, 'purchase_price' => 7, 'average_cost' => null], [10], $other);
        $empty = Shop::factory()->create(['user_id' => $this->owner->id]);

        $stats = Shop::stockStatsFor([$this->shop->id, $other->id, $empty->id]);

        foreach ([$this->shop, $other] as $shop) {
            $products = $shop->products()->whereNull('parent_id')->get();
            $this->assertEquals([
                'products' => $products->count(),
                'stock_units' => Unit::round($products->sum(fn ($p) => $p->totalStock())),
                'stock_value' => round($products->sum(fn ($p) => $p->stockValue()), 2),
                'low_stock' => $products->filter(fn ($p) => $p->isLowStock())->count(),
            ], $stats[$shop->id]);
            $this->assertSame($stats[$shop->id], $shop->stockStats());
        }
        // Figures worked out by hand, so that both writings cannot drift together.
        $this->assertSame(5, $stats[$this->shop->id]['products']);
        $this->assertSame(2, $stats[$this->shop->id]['low_stock']);
        $this->assertSame(['products' => 1, 'stock_units' => 13.0, 'stock_value' => 91.0, 'low_stock' => 1], $stats[$other->id]);
        $this->assertSame(['products' => 0, 'stock_units' => 0.0, 'stock_value' => 0.0, 'low_stock' => 0], $stats[$empty->id]);
    }

    public function test_the_shops_page_does_not_query_more_as_shops_are_added(): void
    {
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->owner)->get("/{$this->owner->code_user}/mes-boutiques")->assertOk();

            return collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'depot_products'))->count();
        };
        $this->assertSame(1, $count());
        Shop::factory()->count(3)->create(['user_id' => $this->owner->id]);
        $this->assertSame(1, $count());
    }

    public function test_the_forms_send_only_the_columns_they_use(): void
    {
        $product = $this->product(['name' => 'Ciment', 'description' => 'Longue description', 'tax_rate' => 18, 'is_active' => true, 'has_variations' => true]);
        $variation = $this->product(['name' => '50 kg', 'parent_id' => $product->id, 'is_active' => true]);
        Customer::factory()->create(['shop_id' => $this->shop->id, 'address' => 'Adresse privée']);

        $forms = [
            'factures/create' => ['shop_id', 'name', 'sku', 'barcode', 'selling_price', 'tax_rate', 'has_variations'],
            'precommandes/create' => ['name', 'sku', 'selling_price', 'has_variations'],
            'purchases/create' => ['name', 'sku', 'purchase_price', 'category'],
        ];
        foreach ($forms as $path => $fields) {
            $row = null;
            $this->actingAs($this->owner)->withSession(['active_shop_id' => $this->shop->id])
                ->get("/{$this->owner->code_user}/{$path}")->assertOk()
                ->assertInertia(function ($page) use (&$row, $product) {
                    // Le catalogue n'alourdit pas la page : il arrive juste après.
                    $page->missing('products')->loadDeferredProps(function ($page) use (&$row, $product) {
                        $row = collect($page->toArray()['props']['products'])->firstWhere('id', $product->id);
                    });
                });

            foreach ($fields as $field) {
                $this->assertArrayHasKey($field, $row, "$path: $field");
            }
            $this->assertArrayNotHasKey('description', $row, $path);
            $this->assertArrayNotHasKey('shop', $row, $path);
            if (in_array('has_variations', $fields, true)) {
                $this->assertSame([$variation->id], array_column($row['variations'], 'id'), $path);
            }
        }
    }

    public function test_the_invoice_form_loads_the_catalogue_of_the_chosen_shop_only(): void
    {
        $mine = $this->product(['name' => 'Ciment', 'is_active' => true]);
        $second = Shop::factory()->create(['user_id' => $this->owner->id]);
        $there = $this->product(['name' => 'Clou', 'is_active' => true, 'shop_id' => $second->id]);
        $foreign = Shop::factory()->create();
        $theirs = $this->product(['name' => 'Secret', 'is_active' => true, 'shop_id' => $foreign->id]);

        $load = function (?int $shopId) {
            $seen = [];
            $this->actingAs($this->owner)->withSession(['active_shop_id' => $this->shop->id])
                ->get("/{$this->owner->code_user}/factures/create" . ($shopId ? "?shop_id={$shopId}" : ''))->assertOk()
                ->assertInertia(function ($page) use (&$seen) {
                    $seen['shop'] = $page->toArray()['props']['selectedShopId'];
                    $page->loadDeferredProps(function ($page) use (&$seen) {
                        $seen['products'] = array_column($page->toArray()['props']['products'], 'id');
                    });
                });

            return $seen;
        };

        $this->assertSame(['shop' => $this->shop->id, 'products' => [$mine->id]], $load(null));
        $this->assertSame(['shop' => $second->id, 'products' => [$there->id]], $load($second->id));
        // La boutique d'un autre compte : on retombe sur la sienne.
        $this->assertSame(['shop' => $this->shop->id, 'products' => [$mine->id]], $load($foreign->id));
    }
}
