<?php

namespace App\Models;

use App\Traits\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** De l'argent sorti du tiroir pendant une session (carburant, dépôt en banque…). */
class CashMovement extends Model
{
    use BelongsToShop;

    protected $fillable = ['shop_id', 'register_session_id', 'user_id', 'type', 'amount', 'reason', 'expense_id', 'approved_by'];

    protected $casts = ['amount' => 'decimal:2'];

    public function session(): BelongsTo
    {
        return $this->belongsTo(RegisterSession::class, 'register_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
