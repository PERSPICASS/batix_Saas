<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Traits\BelongsToShop;

class Customer extends Model
{
    use BelongsToShop, HasFactory;

    protected $fillable = [
        'shop_id',
        'name',
        'email',
        'phone',
        'address',
        'notes',
        'is_active',
        'ncc',
        'fne_template',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function credits(): HasMany
    {
        return $this->hasMany(CustomerCredit::class);
    }

    /** L'avoir disponible : la somme de ses mouvements. */
    public function creditBalance(): float
    {
        return round((float) $this->credits()->sum('amount'), 2);
    }

    public function loyaltyMovements(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(LoyaltyMovement::class);
    }

    /** Le solde de points : la somme de ses mouvements. */
    public function loyaltyPoints(): int
    {
        return (int) $this->loyaltyMovements()->sum('points');
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    public function recurringInvoices(): HasMany
    {
        return $this->hasMany(RecurringInvoice::class);
    }

    public function preorders(): HasMany
    {
        return $this->hasMany(Preorder::class);
    }

    /**
     * Les clients qu'on ne supprime plus, seulement désactivables. Les factures suivent leur
     * client en cascade : effacer la fiche effacerait des pièces comptables et leurs numéros,
     * même pour une facture déjà supprimée (d'où withTrashed).
     */
    public function scopeWithHistory(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->whereHas('invoices', fn ($invoices) => $invoices->withTrashed())
            ->orWhereHas('quotes')
            ->orWhereHas('sales')
            ->orWhereHas('recurringInvoices')
            ->orWhereHas('preorders'));
    }
}
