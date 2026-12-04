<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Caisse, étape 4 :
 * - la référence de transaction d'un paiement mobile money (facultative, rapprochée à
 *   la clôture : oublis et doublons signalés) ;
 * - le billetage de la clôture (nombre de billets et pièces par coupure) ;
 * - le prix catalogue d'une ligne vendue (`list_price`), pour montrer la remise par
 *   ligne : `unit_price` reste le prix réellement facturé, sur lequel tout se calcule
 *   (totaux, TVA, retours) ;
 * - la remise maximale qu'un caissier peut consentir sous le prix catalogue (vide :
 *   pas de limite, comme avant).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_payments', function (Blueprint $table) {
            $table->string('reference', 60)->nullable();
            $table->index(['shop_id', 'reference']);
        });

        Schema::table('register_sessions', function (Blueprint $table) {
            $table->json('counted_breakdown')->nullable();
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->decimal('max_cashier_discount', 5, 2)->nullable();
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('list_price', 15, 2)->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE shops ADD CONSTRAINT shops_max_cashier_discount_check CHECK (max_cashier_discount IS NULL OR (max_cashier_discount >= 0 AND max_cashier_discount <= 100))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE shops DROP CONSTRAINT IF EXISTS shops_max_cashier_discount_check');
        }

        Schema::table('sale_items', fn (Blueprint $t) => $t->dropColumn('list_price'));
        Schema::table('shops', fn (Blueprint $t) => $t->dropColumn('max_cashier_discount'));
        Schema::table('register_sessions', fn (Blueprint $t) => $t->dropColumn('counted_breakdown'));
        Schema::table('sale_payments', function (Blueprint $t) {
            $t->dropIndex(['shop_id', 'reference']);
            $t->dropColumn('reference');
        });
    }
};
