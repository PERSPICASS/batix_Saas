<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Le devis dont une facture est issue. Rien ne le retenait, si bien qu'un devis accepté
 * pouvait être converti autant de fois qu'on cliquait. Pas de contrainte unique : une
 * facture annulée doit permettre de reconvertir le devis.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('quote_id')->nullable()->constrained()->nullOnDelete();
            $table->index('quote_id');
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('quote_id');
        });
    }
};
