<?php

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Un ticket mis de côté pour servir un autre client. Rien n'est réservé : le stock ne
 * bouge qu'à l'encaissement, quand le ticket est repris et validé.
 */
class HeldSale extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'cash_register_id', 'user_id', 'customer_id', 'label', 'total', 'cart'];

    protected $casts = ['cart' => 'array', 'total' => 'decimal:2'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
