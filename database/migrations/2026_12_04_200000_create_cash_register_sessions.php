<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sessions de caisse : on ouvre une caisse avec un fond, on y encaisse, on en sort de
 * l'argent, on la clôture en comptant les espèces. Chaque vente, paiement et retour
 * porte la session où il a eu lieu ; la clôture compte tout ce qui y est rattaché.
 *
 * Toutes les FK vers shops cascadent : une FK RESTRICT bloquait déjà la suppression
 * d'un compte (AccountDeletion).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('register_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_register_id')->constrained()->cascadeOnDelete();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            // Le nom figé à l'ouverture : un compte supprimé ne vide pas l'historique.
            $table->string('opened_by_name')->nullable();
            $table->timestamp('opened_at');
            $table->decimal('opening_float', 15, 2)->default(0);
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('closed_by_name')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->decimal('expected_cash', 15, 2)->nullable();
            $table->decimal('counted_cash', 15, 2)->nullable();
            $table->string('closing_notes', 500)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'opened_at']);
        });

        // Une caisse n'a qu'une session ouverte ; un vendeur non plus. Index partiels :
        // la règle tient même entre deux requêtes simultanées.
        DB::statement('CREATE UNIQUE INDEX register_sessions_one_open_per_register ON register_sessions (cash_register_id) WHERE closed_at IS NULL');
        DB::statement('CREATE UNIQUE INDEX register_sessions_one_open_per_user ON register_sessions (opened_by) WHERE closed_at IS NULL');

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('register_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 10)->default('out');
            $table->decimal('amount', 15, 2);
            $table->string('reason', 255);
            $table->foreignId('expense_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('held_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_register_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('label', 255);
            $table->decimal('total', 15, 2)->default(0);
            // Le ticket tel qu'il était : lignes (prix négocié, quantités), remise.
            $table->json('cart');
            $table->timestamps();

            $table->index(['shop_id', 'created_at']);
        });

        foreach (['sales', 'sale_payments', 'returns'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('register_session_id')->nullable()->constrained()->nullOnDelete();
                $t->index('register_session_id');
            });
        }

        // Ce qu'un retour a réellement fait sortir du tiroir : la hausse de la monnaie
        // rendue. `refund_amount` est la baisse du total, qui sur une vente à crédit
        // efface d'abord la dette sans qu'un franc ne sorte.
        Schema::table('returns', function (Blueprint $t) {
            $t->decimal('refund_cash', 15, 2)->default(0);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_type_check CHECK (type IN ('out', 'in'))");
            DB::statement('ALTER TABLE cash_movements ADD CONSTRAINT cash_movements_amount_check CHECK (amount > 0)');
            DB::statement('ALTER TABLE register_sessions ADD CONSTRAINT register_sessions_float_check CHECK (opening_float >= 0)');
        }

        // Chaque boutique existante a sa « Caisse 1 ».
        DB::statement("INSERT INTO cash_registers (shop_id, name, is_active, created_at, updated_at) SELECT id, 'Caisse 1', true, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP FROM shops");

        // La session devient obligatoire pour encaisser, et un module absent vaut un
        // refus : sans cette reprise, tout vendeur aux permissions enregistrées se
        // retrouvait incapable de vendre le jour de la mise à jour.
        DB::statement("
            INSERT INTO user_permissions (user_id, module, can_view, can_create, can_edit, can_delete, created_at, updated_at)
            SELECT user_id, 'cash_register', true, true, true, can_delete, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            FROM user_permissions
            WHERE module = 'sales' AND can_create = true
        ");
    }

    public function down(): void
    {
        DB::table('user_permissions')->where('module', 'cash_register')->delete();

        Schema::table('returns', function (Blueprint $t) {
            $t->dropColumn('refund_cash');
        });

        foreach (['returns', 'sale_payments', 'sales'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['register_session_id']);
                $t->dropConstrainedForeignId('register_session_id');
            });
        }

        Schema::dropIfExists('held_sales');
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('register_sessions');
        Schema::dropIfExists('cash_registers');
    }
};
