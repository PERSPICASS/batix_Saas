<?php

namespace App\Models;

use App\Support\PaymentMethod;
use App\Traits\BelongsToShop;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Une session de caisse : de l'ouverture (fond de caisse) à la clôture (comptage).
 *
 * Les espèces attendues ne sont jamais stockées tant que la session est ouverte : elles
 * se recalculent depuis ce qui y est rattaché (paiements, sorties, retours), et sont
 * figées à la clôture avec le montant compté.
 */
class RegisterSession extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id', 'cash_register_id', 'opened_by', 'opened_by_name', 'opened_at', 'opening_float',
        'closed_by', 'closed_by_name', 'closed_at', 'expected_cash', 'counted_cash', 'closing_notes',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'opening_float' => 'decimal:2',
        'expected_cash' => 'decimal:2',
        'counted_cash' => 'decimal:2',
    ];

    public function register(): BelongsTo
    {
        return $this->belongsTo(CashRegister::class, 'cash_register_id');
    }

    public function sales(): HasMany
    {
        return $this->hasMany(Sale::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class);
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /**
     * La session de ce vendeur, dans cette boutique, qui couvrait l'instant donné : la
     * vente au comptoir (maintenant) ou la vente hors ligne synchronisée plus tard.
     */
    public static function coveringFor(?int $userId, int $shopId, ?CarbonInterface $at = null): ?self
    {
        if (!$userId) {
            return null;
        }

        $query = static::where('opened_by', $userId)->where('shop_id', $shopId);

        // Maintenant : seule une session encore ouverte compte — une caisse clôturée à
        // cette seconde même ne prend plus de vente.
        if ($at === null) {
            return $query->whereNull('closed_at')->first();
        }

        return $query->where('opened_at', '<=', $at)
            ->where(fn ($q) => $q->whereNull('closed_at')->orWhere('closed_at', '>=', $at))
            ->latest('opened_at')
            ->first();
    }

    /** La session ouverte de ce vendeur, où qu'elle soit. */
    public static function openFor(User $user): ?self
    {
        return static::where('opened_by', $user->id)->whereNull('closed_at')->first();
    }

    /**
     * Les paiements qui comptent : ceux d'une vente annulée ont été rendus au client.
     */
    private function countedPayments()
    {
        return $this->payments()->whereHas('sale', fn ($q) => $q->where('status', '!=', 'cancelled'));
    }

    /** @return array<string, float> montant encaissé par moyen, net de la monnaie rendue */
    public function totalsByMethod(): array
    {
        return $this->countedPayments()
            ->selectRaw('method, SUM(amount) AS total')
            ->groupBy('method')
            ->pluck('total', 'method')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();
    }

    public function cashOut(): float
    {
        return round((float) $this->movements()->where('type', 'out')->sum('amount')
            - (float) $this->movements()->where('type', 'in')->sum('amount'), 2);
    }

    public function cashRefunds(): float
    {
        return round((float) $this->returns()->where('refund_method', 'cash')->sum('refund_cash'), 2);
    }

    /** Ce que le tiroir doit contenir : fond + espèces encaissées − sorties − remboursements. */
    public function expectedCash(): float
    {
        if (!$this->isOpen() && $this->expected_cash !== null) {
            return (float) $this->expected_cash;
        }

        $cashIn = $this->totalsByMethod()[PaymentMethod::CASH] ?? 0;

        return round((float) $this->opening_float + $cashIn - $this->cashOut() - $this->cashRefunds(), 2);
    }
}
