<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - `credit_notes.settlement` : ce que devient l'argent d'une facture déjà payée, soit porté
 *   au crédit du client, soit remboursé (`refund_method`). Nul pour un avoir sur une facture
 *   non payée, qui ne fait que baisser la somme due, et pour les avoirs antérieurs.
 * - `register_sessions.closing_approved_by_name` : le gérant qui a validé un écart de caisse.
 *   Son nom, comme `closed_by_name` : la trace survit au compte. Pas de clé étrangère, car
 *   SQLite reconstruirait la table et l'index « une session ouverte par caisse » y perdrait
 *   sa condition.
 *
 * Clé en nullOnDelete : une clé RESTRICT bloquerait la suppression de compte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('credit_notes', function (Blueprint $table) {
            $table->string('settlement', 20)->nullable();
            $table->string('refund_method', 20)->nullable();
        });

        Schema::table('customer_credits', function (Blueprint $table) {
            $table->foreignId('credit_note_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('register_sessions', function (Blueprint $table) {
            $table->string('closing_approved_by_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('register_sessions', fn (Blueprint $table) => $table->dropColumn('closing_approved_by_name'));
        Schema::table('customer_credits', fn (Blueprint $table) => $table->dropConstrainedForeignId('credit_note_id'));
        Schema::table('credit_notes', fn (Blueprint $table) => $table->dropColumn(['settlement', 'refund_method']));
    }
};
