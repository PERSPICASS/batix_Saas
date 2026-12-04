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

    protected $fillable = ['sale_id', 'shop_id', 'user_id', 'method', 'amount', 'kind'];

    protected $casts = ['amount' => 'decimal:2'];

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
