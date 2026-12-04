<?php

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un mouvement de points de fidélité : gagnés (+), dépensés (−), ajustés. */
class LoyaltyMovement extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'customer_id', 'sale_id', 'user_id', 'points', 'type', 'notes'];

    protected $casts = ['points' => 'integer'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
