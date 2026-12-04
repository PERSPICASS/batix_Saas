<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Une vente peut être payée par plusieurs moyens (espèces + Wave…), et le mobile money
 * se distingue par opérateur. `sales.payment_method` reste le résumé (moyen unique,
 * « multiple », « credit ») que lisent les rapports et les exports ; le détail est ici.
 *
 * `amount` est ce qui reste dans la caisse : la monnaie rendue en est déjà retirée
 * (négatif en espèces quand un échange rend plus que ce qui a été donné).
 */
return new class extends Migration
{
    private const MONEY = ['cash', 'orange_money', 'mtn_momo', 'moov_money', 'wave', 'card', 'transfer', 'check', 'mobile'];

    public function up(): void
    {
        Schema::create('sale_payments', function (Blueprint $table) {
            $table->id();
            // Cascade, jamais RESTRICT : une FK bloquante empêchait déjà la suppression
            // d'un compte (AccountDeletion).
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('method', 30);
            $table->decimal('amount', 15, 2);
            // « sale » : payé au passage en caisse. « credit_repayment » : versé plus tard
            // sur une créance.
            $table->string('kind', 20)->default('sale');
            $table->timestamps();

            $table->index(['shop_id', 'created_at']);
            $table->index('sale_id');
        });

        $sale = [...self::MONEY, 'multiple', 'credit'];
        // « unspecified » : seulement les ventes d'avant ce détail dont le moyen est perdu
        // (« multiple », acompte d'un crédit).
        $line = [...self::MONEY, 'unspecified'];

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_payment_method_check');
            DB::statement('ALTER TABLE sales ADD CONSTRAINT sales_payment_method_check CHECK (payment_method IN (' . $this->quoted($sale) . '))');
            DB::statement('ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_method_check CHECK (method IN (' . $this->quoted($line) . '))');
            // Négatif seulement en espèces : la monnaie rendue sur un échange contre moins cher.
            DB::statement("ALTER TABLE sale_payments ADD CONSTRAINT sale_payments_amount_check CHECK (amount > 0 OR (method = 'cash' AND amount < 0))");
        }

        // Reprise : une ligne par vente existante, pour ce qui a réellement été encaissé
        // (sans la monnaie rendue ni les avoirs, qui ne sont pas de l'argent remis).
        DB::statement("
            INSERT INTO sale_payments (sale_id, shop_id, user_id, method, amount, kind, created_at, updated_at)
            SELECT id, shop_id, user_id,
                   CASE WHEN payment_method IN (" . $this->quoted(self::MONEY) . ") THEN payment_method ELSE 'unspecified' END,
                   amount_paid - change_amount - COALESCE(exchange_credit, 0) - COALESCE(store_credit_used, 0),
                   'sale', created_at, created_at
            FROM sales
            WHERE amount_paid - change_amount - COALESCE(exchange_credit, 0) - COALESCE(store_credit_used, 0) > 0
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_payments');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("UPDATE sales SET payment_method = 'mobile' WHERE payment_method IN ('orange_money', 'mtn_momo', 'moov_money', 'wave')");
            DB::statement('ALTER TABLE sales DROP CONSTRAINT IF EXISTS sales_payment_method_check');
            DB::statement("ALTER TABLE sales ADD CONSTRAINT sales_payment_method_check CHECK (payment_method IN ('cash', 'card', 'transfer', 'check', 'mobile', 'multiple', 'credit'))");
        }
    }

    private function quoted(array $values): string
    {
        return implode(', ', array_map(fn ($v) => "'{$v}'", $values));
    }
};
