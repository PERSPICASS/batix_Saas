<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Le ticket de caisse : largeur du rouleau (58 ou 80 mm) et impression automatique
 * après chaque vente. 80 mm et automatique par défaut : c'est le comportement d'avant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->unsignedSmallInteger('receipt_width')->default(80);
            $table->boolean('receipt_auto_print')->default(true);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE shops ADD CONSTRAINT shops_receipt_width_check CHECK (receipt_width IN (58, 80))');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE shops DROP CONSTRAINT IF EXISTS shops_receipt_width_check');
        }

        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn(['receipt_width', 'receipt_auto_print']);
        });
    }
};
