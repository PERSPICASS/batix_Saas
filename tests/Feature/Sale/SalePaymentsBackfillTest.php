<?php

namespace Tests\Feature\Sale;

use App\Models\Shop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * La migration reprend les ventes d'avant les paiements détaillés : une ligne par vente,
 * pour l'argent réellement resté en caisse. Les rapports n'ont ainsi qu'une source.
 */
class SalePaymentsBackfillTest extends TestCase
{
    use RefreshDatabase;

    private function insertSale(Shop $shop, string $number, array $money): int
    {
        return DB::table('sales')->insertGetId(array_merge([
            'shop_id' => $shop->id,
            'user_id' => $shop->user_id,
            'ticket_number' => $number,
            'sale_date' => now(),
            'created_at' => now()->subDays(3),
            'updated_at' => now()->subDays(3),
        ], $money));
    }

    public function test_existing_sales_get_one_payment_line_net_of_change_and_credits(): void
    {
        $shop = Shop::factory()->create();
        $cash = $this->insertSale($shop, 'T1', ['payment_method' => 'cash', 'total' => 7500, 'amount_paid' => 10000, 'change_amount' => 2500]);
        $mobile = $this->insertSale($shop, 'T2', ['payment_method' => 'mobile', 'total' => 5000, 'amount_paid' => 5000]);
        $deposit = $this->insertSale($shop, 'T3', ['payment_method' => 'credit', 'total' => 9000, 'amount_paid' => 3000, 'remaining_amount' => 6000]);
        $byCredit = $this->insertSale($shop, 'T4', ['payment_method' => 'cash', 'total' => 4000, 'amount_paid' => 4000, 'store_credit_used' => 4000]);

        Schema::drop('sale_payments');
        (require database_path('migrations/2026_12_04_100000_create_sale_payments_table.php'))->up();

        $lines = DB::table('sale_payments')->orderBy('sale_id')->get()
            ->mapWithKeys(fn ($p) => [$p->sale_id => [$p->method, (float) $p->amount, $p->kind]])->all();

        $this->assertSame([
            $cash => ['cash', 7500.0, 'sale'],
            $mobile => ['mobile', 5000.0, 'sale'],
            $deposit => ['unspecified', 3000.0, 'sale'],
        ], $lines, "Une vente payée tout en avoir n'a rien laissé en caisse : pas de ligne.");
        $this->assertSame(now()->subDays(3)->toDateString(), substr((string) DB::table('sale_payments')->where('sale_id', $cash)->value('created_at'), 0, 10));
    }
}
