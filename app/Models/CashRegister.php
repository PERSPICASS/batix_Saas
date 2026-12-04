<?php

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Une caisse de la boutique (« Caisse 1 », « Comptoir »…), ouverte par sessions. */
class CashRegister extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'name', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function sessions(): HasMany
    {
        return $this->hasMany(RegisterSession::class);
    }

    public function openSession(): HasOne
    {
        return $this->hasOne(RegisterSession::class)->whereNull('closed_at');
    }
}
