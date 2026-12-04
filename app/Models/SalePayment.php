<?php

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un encaissement sur une vente : un moyen, un montant net de la monnaie rendue.
 * Une vente en a plusieurs quand le client paie en partie en espèces et en partie par
 * mobile money, et une créance en reçoit de nouveaux à chaque remboursement.
 */
class SalePayment extends Model
{
    use BelongsToShop;

    protected $fillable = ['sale_id', 'shop_id', 'user_id', 'method', 'amount', 'kind', 'register_session_id', 'reference'];

    protected static function booted(): void
    {
        // Un remboursement de créance tombe dans la caisse de celui qui l'encaisse, au
        // moment où il l'encaisse — pas dans la session de la vente d'origine.
        static::creating(function (self $payment) {
            if ($payment->kind === 'credit_repayment' && $payment->register_session_id === null) {
                $payment->register_session_id = RegisterSession::coveringFor($payment->user_id, $payment->shop_id)?->id;
            }
        });
    }

    protected $casts = ['amount' => 'decimal:2'];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
