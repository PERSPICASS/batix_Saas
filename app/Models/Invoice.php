<?php

namespace App\Models;

use App\Support\Unit;
use App\Support\DocumentNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Services\StockMovementService;
use App\Traits\CertifiedByFne;
use App\Support\GlobalDiscount;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\BelongsToShop;

class Invoice extends Model
{
    use BelongsToShop, CertifiedByFne, HasFactory, SoftDeletes;

    /** Posé à l'enregistrement qui fait quitter le brouillon, lu juste après. */
    private bool $leavingDraft = false;

    /** Délai de paiement quand aucune échéance n'est saisie. */
    public const DEFAULT_DUE_DAYS = 30;

    protected $appends = ['is_overdue'];

    protected $fillable = [
        'shop_id',
        'quote_id',
        'customer_id',
        'user_id',
        'invoice_number',
        'invoice_date',
        'due_date',
        'status',
        'stock_released_at',
        'payment_method',
        'subtotal',
        'tax_amount',
        'discount_amount',
        'total',
        'notes',
        'recurring_invoice_id',
    ];

    protected $casts = [
        'invoice_date' => 'date',
        'stock_released_at' => 'datetime',
        'due_date' => 'date',
        'subtotal' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total' => 'decimal:2',
        'fne_certified_at' => 'datetime',
        'fne_response' => 'array',
    ];

    /** La réponse brute de la DGI sert à l'audit, pas aux pages. */
    protected $hidden = [
        'fne_response',
    ];

    protected static function boot()
    {
        parent::boot();
        
        static::creating(function ($invoice) {
            if (!$invoice->invoice_number) {
                $invoice->invoice_number = static::generateInvoiceNumber($invoice->shop_id);
            }
        });
        
        // L'émission — création directement émise, ou brouillon qui passe à `sent`/`paid` —
        // est le seul moment où la facture part à la FNE : c'est là qu'elle se fige. Placé
        // sur le modèle plutôt que dans les contrôleurs pour couvrir tous les chemins
        // (web, API, envoi par mail). Les factures déjà émises avant l'activation de la
        // FNE ne partent pas quand on les marque payées : elles ne quittent pas le brouillon.
        static::saving(function ($invoice) {
            $issuing = $invoice->isDirty('status')
                && in_array($invoice->status, ['sent', 'paid'], true)
                && in_array($invoice->getOriginal('status'), [null, 'draft'], true);

            // Une facture émise a toujours une échéance : sans elle, elle ne passait
            // jamais « En retard » et personne ne la relançait.
            if ($issuing && $invoice->due_date === null && $invoice->invoice_date !== null) {
                $invoice->due_date = $invoice->invoice_date->copy()->addDays(self::DEFAULT_DUE_DAYS);
            }

            $invoice->leavingDraft = $issuing && $invoice->fne_status === null;
        });

        static::saved(function ($invoice) {
            if ($invoice->leavingDraft) {
                $invoice->leavingDraft = false;

                if ($invoice->shop?->fneActive()) {
                    $invoice->queueFneCertification();
                }
            }
        });
    }

    /**
     * `withTrashed()` est ce qui empêche la réattribution d'un numéro : le numéro est
     * calculé à partir du plus élevé déjà émis, donc ignorer les factures annulées
     * reviendrait à redonner leur numéro à la facture suivante. Deux documents
     * distincts porteraient la même identité — et la contrainte unique
     * [shop_id, invoice_number] ne pourrait rien y faire puisqu'elle voit, elle, la
     * ligne conservée. Un trou dans la séquence est le comportement voulu.
     */
    public static function generateInvoiceNumber($shopId): string
    {
        return DocumentNumber::next(
            static::withTrashed()->where('shop_id', $shopId),
            'invoice_number',
            static::numberPrefix($shopId) . date('Ym'),
        );
    }

    /** Le préfixe choisi dans les Paramètres (« FAC », « FAC- »…), « INV- » à défaut. */
    public static function numberPrefix($shopId): string
    {
        $prefix = trim(preg_replace('/[^A-Za-z0-9-]/', '', (string) Shop::whereKey($shopId)->value('invoice_prefix')), '-');

        return ($prefix !== '' ? $prefix : 'INV') . '-';
    }

    /**
     * Émise, non payée, échéance dépassée. Calculé à la lecture : rien n'écrit le statut
     * `overdue`, qui restait donc toujours à zéro. Une facture émise avant que l'échéance
     * devienne obligatoire est jugée sur le délai par défaut, sans retoucher le document.
     */
    public function scopeOverdue($query)
    {
        return $query->where('invoices.status', 'sent')->where(fn ($q) => $q
            ->whereDate('invoices.due_date', '<', today()->toDateString())
            ->orWhere(fn ($q) => $q->whereNull('invoices.due_date')
                ->whereDate('invoices.invoice_date', '<', today()->subDays(self::DEFAULT_DUE_DAYS)->toDateString())));
    }

    public function getIsOverdueAttribute(): bool
    {
        $due = $this->due_date ?? $this->invoice_date?->copy()->addDays(self::DEFAULT_DUE_DAYS);

        return $this->status === 'sent' && $due !== null && $due->lt(today());
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function recurringInvoice(): BelongsTo
    {
        return $this->belongsTo(RecurringInvoice::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function creditNotes(): HasMany
    {
        return $this->hasMany(CreditNote::class);
    }

    /**
     * Montant déjà crédité par avoir. La facture, elle, n'est jamais retouchée : c'est la
     * somme des avoirs qui vient s'y opposer.
     */
    public function creditedTotal(): float
    {
        return (float) $this->creditNotes()->sum('total');
    }

    /**
     * Ce que la facture représente réellement, avoirs déduits.
     */
    public function netTotal(): float
    {
        return round((float) $this->total - $this->creditedTotal(), 2);
    }

    /**
     * Une facture n'est créditable que si elle a été émise et pas annulée — un brouillon
     * n'a rien produit à corriger, une facture annulée n'a jamais rien valu — et s'il
     * reste au moins une ligne dont la quantité n'est pas intégralement créditée.
     */
    public function isCreditable(): bool
    {
        if (!in_array($this->status, ['sent', 'paid'], true)) {
            return false;
        }

        return $this->items->contains(fn ($item) => $item->quantityCreditable() > 0);
    }

    /**
     * Sortir la marchandise du stock, une seule fois.
     *
     * Appelée à l'émission — pas à la création des lignes : un brouillon se modifie
     * librement et ses lignes sont détruites puis recréées à chaque enregistrement, si bien
     * qu'une sortie à ce moment décrémenterait à chaque passage.
     *
     * `stock_released_at` rend l'appel idempotent : émettre puis marquer payée ne sort la
     * marchandise qu'une fois, quel que soit le nombre d'appels.
     *
     * Les factures récurrentes en sont exclues. Elles rebillent un contrat à chaque
     * échéance ; décrémenter à chaque fois viderait le stock d'un produit jamais livré.
     *
     * @throws ValidationException si le stock ne suffit pas.
     */
    public function releaseStock(): void
    {
        // La garde est ici et pas seulement chez les appelants : une facture non émise
        // n'a rien livré, et un futur appel mal placé ne doit pas pouvoir vider le stock
        // sur un brouillon.
        if (!in_array($this->status, ['sent', 'paid'], true)) {
            return;
        }

        if ($this->stock_released_at !== null || $this->recurring_invoice_id !== null) {
            return;
        }

        DB::transaction(function () {
            $needed = [];
            foreach ($this->items as $item) {
                if ($item->product_id) {
                    $needed[$item->product_id] = Unit::round(($needed[$item->product_id] ?? 0) + $item->quantity);
                }
            }

            if (empty($needed)) {
                $this->forceFill(['stock_released_at' => now()])->save();

                return;
            }

            // Verrouiller avant de vérifier : deux émissions simultanées de la dernière
            // pièce passeraient sinon toutes deux le contrôle. Même garde que la vente au
            // comptoir (SaleCreationService).
            // Bornée à la boutique de la facture : une ligne ne sort jamais le stock d'un
            // produit qui ne lui appartient pas, même si la validation venait à le laisser passer.
            $products = Product::whereIn('id', array_keys($needed))->where('shop_id', $this->shop_id)->lockForUpdate()->get()->keyBy('id');

            $errors = [];
            foreach ($needed as $productId => $quantity) {
                $product = $products->get($productId);

                if ($product && $product->track_stock && $product->stock_quantity < $quantity) {
                    $errors['stock'][] = "Stock insuffisant pour « {$product->name} » (disponible : {$product->stock_quantity}, demandé : {$quantity}).";
                }
            }

            if (!empty($errors)) {
                throw ValidationException::withMessages($errors);
            }

            foreach ($needed as $productId => $quantity) {
                if ($product = $products->get($productId)) {
                    StockMovementService::recordInvoiceIssue($product, $quantity, $this->shop_id, $this);
                }
            }

            $this->forceFill(['stock_released_at' => now()])->save();
        });
    }

    /**
     * Remettre en stock une facture annulée qui l'avait sorti.
     *
     * La marchandise n'a pas été vendue : la garder sortie fausserait l'inventaire.
     */
    public function restoreStock(): void
    {
        if ($this->stock_released_at === null) {
            return;
        }

        DB::transaction(function () {
            foreach ($this->items as $item) {
                if (!$item->product_id || !$item->product) {
                    continue;
                }

                StockMovementService::recordInvoiceCancellation(
                    $item->product,
                    (float) $item->quantity,
                    $this->shop_id,
                    $this
                );
            }

            $this->forceFill(['stock_released_at' => null])->save();
        });
    }

    public function calculateTotals(): void
    {
        // item.total est TTC (subtotal + tax_amount, voir InvoiceItem::saving()) : soustraire
        // la taxe de chaque ligne pour obtenir un sous-total HT, sans quoi la taxe était
        // comptée deux fois dans le total de la facture.
        $subtotal = (float) $this->items->sum(fn ($item) => $item->total - $item->tax_amount);
        $grossTax = (float) $this->items->sum('tax_amount');

        // La remise du document réduit la base imposable : elle était auparavant retranchée
        // du TTC, après la TVA, ce qui surévaluait la taxe déclarée.
        $discount = GlobalDiscount::effective($subtotal, $this->discount_amount);
        $tax = round($grossTax * GlobalDiscount::ratio($subtotal, $discount), 2);

        // `subtotal` reste la base AVANT remise : c'est ce qu'attend le document imprimé,
        // qui affiche le sous-total puis la remise sur deux lignes distinctes.
        $this->subtotal = $subtotal;
        $this->tax_amount = $tax;
        $this->total = round($subtotal - $discount + $tax, 2);
        $this->save();
    }

    public function isPaid(): bool
    {
        return $this->status === 'paid';
    }

    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    public function toRecurringInvoice(string $frequency = 'monthly', ?\DateTime $startDate = null, ?\DateTime $endDate = null): RecurringInvoice
    {
        $this->load('items');

        $recurringInvoice = RecurringInvoice::create([
            'shop_id' => $this->shop_id,
            'customer_id' => $this->customer_id,
            'user_id' => $this->user_id,
            'invoice_prefix' => 'REC-' . now()->format('Ym'),
            'start_date' => ($startDate ?? now())->toDateString(),
            'end_date' => $endDate?->toDateString(),
            'frequency' => $frequency,
            'next_invoice_date' => ($startDate ?? now())->toDateString(),
            'subtotal' => $this->subtotal,
            'tax_amount' => $this->tax_amount,
            'total' => $this->total,
            'notes' => $this->notes,
            'is_active' => true,
        ]);

        foreach ($this->items as $item) {
            $recurringInvoice->items()->create([
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit_price' => $item->unit_price,
                'tax_rate' => $item->tax_rate,
                'discount_amount' => $item->discount_amount,
            ]);
        }

        return $recurringInvoice;
    }
}
