<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Caisse, étape 5 :
 * - l'écran client : un code court, propre à la session, qui ouvre l'affichage du ticket
 *   sur un second écran ou une tablette ;
 * - la fidélité : barème par boutique (désactivé par défaut), registre des points par
 *   client, points gagnés et dépensés portés par la vente ;
 * - la validation par un gérant : son code PIN (haché), et qui a validé quoi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('register_sessions', function (Blueprint $table) {
            $table->string('display_code', 12)->nullable()->unique();
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->boolean('loyalty_enabled')->default(false);
            // 1 point par tranche de `loyalty_earn_per` payée ; 1 point vaut
            // `loyalty_point_value` ; utilisable à partir de `loyalty_min_redeem` points.
            $table->decimal('loyalty_earn_per', 12, 2)->default(1000);
            $table->decimal('loyalty_point_value', 12, 2)->default(10);
            $table->unsignedInteger('loyalty_min_redeem')->default(100);
        });

        // Le solde d'un client est la somme de ses mouvements, comme pour l'avoir : rien
        // à resynchroniser, chaque gain et chaque dépense reste traçable.
        Schema::create('loyalty_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->integer('points');
            // earn, redeem, adjust (retour, annulation, réactivation)
            $table->string('type', 20);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'created_at']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->unsignedInteger('loyalty_points_used')->default(0);
            $table->decimal('loyalty_amount', 15, 2)->default(0);
            $table->unsignedInteger('loyalty_points_earned')->default(0);
            // Le gérant qui a autorisé une remise au-delà du plafond d'un caissier.
            $table->foreignId('discount_approved_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('approval_pin')->nullable();
        });

        Schema::table('cash_movements', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('returns', function (Blueprint $table) {
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE loyalty_movements ADD CONSTRAINT loyalty_movements_type_check CHECK (type IN ('earn', 'redeem', 'adjust'))");
            DB::statement('ALTER TABLE shops ADD CONSTRAINT shops_loyalty_rates_check CHECK (loyalty_earn_per > 0 AND loyalty_point_value > 0)');
        }
    }

    public function down(): void
    {
        foreach (['returns', 'cash_movements'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropConstrainedForeignId('approved_by'));
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('approval_pin'));
        Schema::table('sales', function (Blueprint $t) {
            $t->dropConstrainedForeignId('discount_approved_by');
            $t->dropColumn(['loyalty_points_used', 'loyalty_amount', 'loyalty_points_earned']);
        });
        Schema::dropIfExists('loyalty_movements');
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE shops DROP CONSTRAINT IF EXISTS shops_loyalty_rates_check');
        }
        Schema::table('shops', fn (Blueprint $t) => $t->dropColumn(['loyalty_enabled', 'loyalty_earn_per', 'loyalty_point_value', 'loyalty_min_redeem']));
        Schema::table('register_sessions', fn (Blueprint $t) => $t->dropColumn('display_code'));
    }
};
