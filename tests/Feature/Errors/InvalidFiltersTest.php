<?php

namespace Tests\Feature\Errors;

use App\Models\Product;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * A filter typed or pasted wrong in the address must never be a server error. SQLite accepts
 * these values silently: this test only bites on Postgres, which the CI uses.
 */
class InvalidFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = Shop::factory()->create();
        $this->owner = User::factory()->create(['role' => 'super_admin', 'shop_id' => $this->shop->id]);
        $this->shop->update(['user_id' => $this->owner->id]);
        $this->subscribeOwnerOf($this->shop);
    }

    public function test_no_page_of_the_account_breaks_on_invalid_filters(): void
    {
        $keys = ['shop_id', 'product_id', 'category_id', 'user_id', 'supplier_id', 'invoice_id', 'preorder_id', 'from_shop_id',
            'date_from', 'date_to', 'start_date', 'end_date', 'year1', 'year2', 'month1', 'month2', 'month_year1', 'month_year2', 'page'];
        $words = ['search', 'status', 'type', 'sort', 'period', 'category', 'payment_method', 'action', 'subject_type'];
        $sets = [
            'text, null bytes' => http_build_query(array_fill_keys($keys, 'abc') + array_fill_keys($words, "\0")),
            'too big, lists' => http_build_query(array_fill_keys($keys, '99999999999999999999') + array_fill_keys($words, ['a'])),
            'empty' => http_build_query(array_fill_keys([...$keys, ...$words], '')),
            'impossible dates' => http_build_query(['date_from' => '2026-02-31', 'date_to' => '2026-13-01', 'start_date' => '2026-02-31', 'end_date' => '2026-02-31']),
        ];

        $broken = [];
        $tested = 0;
        foreach (Route::getRoutes() as $route) {
            if (!in_array('GET', $route->methods(), true) || $route->parameterNames() !== ['code_user']) {
                continue;
            }
            $path = str_replace('{code_user}', $this->owner->code_user, $route->uri());
            $tested++;
            foreach ($sets as $label => $query) {
                // Un point de reprise par page : sur Postgres, une requête refusée ferait échouer toutes les suivantes.
                DB::beginTransaction();
                $status = $this->actingAs($this->owner)->withSession(['active_shop_id' => $this->shop->id])->get("/{$path}?{$query}")->getStatusCode();
                DB::rollBack();
                if ($status >= 500) {
                    $broken[] = "{$route->uri()} ({$label}): {$status}";
                }
            }
        }

        $this->assertGreaterThan(30, $tested);
        $this->assertSame([], $broken);
    }

    public function test_an_invalid_filter_is_ignored_and_a_valid_one_still_works(): void
    {
        $mine = Product::factory()->create(['shop_id' => $this->shop->id]);
        $get = fn (string $query) => $this->actingAs($this->owner)->get("/{$this->owner->code_user}/stocks?{$query}")->assertOk();

        $get('product_id=abc&date_from=2026-02-31')->assertInertia(fn ($page) => $page
            ->missing('filters.product_id')->missing('filters.date_from'));
        $get("product_id={$mine->id}&date_from=2026-02-28")->assertInertia(fn ($page) => $page
            ->where('filters.product_id', (string) $mine->id)->where('filters.date_from', '2026-02-28'));
    }
}
