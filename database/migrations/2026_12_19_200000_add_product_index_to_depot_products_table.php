<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le seul index était unique(depot_id, product_id) : inutilisable pour « le stock en dépôt de
 * ce produit », qui relisait toute la table à chaque produit (Mes boutiques, fiche produit).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('depot_products', fn (Blueprint $table) => $table->index('product_id'));
    }

    public function down(): void
    {
        Schema::table('depot_products', fn (Blueprint $table) => $table->dropIndex(['product_id']));
    }
};
