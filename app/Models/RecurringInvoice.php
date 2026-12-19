<?php

namespace App\Models;

use App\Support\ConcurrencySafe;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use App\Traits\BelongsToShop;

class RecurringInvoice extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'shop_id',
        'customer_id',
        'user_id',
        'invoice_prefix',
        'subtotal',
        'tax_amount',
        'total',
        'notes',
        'frequency',
        'start_date',
        'end_date',
        'next_invoice_date',
        'last_generated_at',
        'is_active',
    ];

    protected $appends = ['status'];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'next_invoice_date' => 'date',
        'last_generated_at' => 'datetime',
        'is_active' => 'boolean',
        'subtotal' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total' => 'decimal:2',
    ];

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

    public function items(): HasMany
    {
        return $this->hasMany(RecurringInvoiceItem::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function generateNextInvoice(): Invoice
    {
        // invoice_number est régénéré à chaque tentative (via le hook `creating` d'Invoice,
        // pas assigné ici) pour rester sûr en cas de collision avec une facture créée au même
        // instant par ailleurs. Le tout est transactionnel : si la création d'une ligne échoue,
        // on ne garde pas de facture partielle ni un next_invoice_date jamais avancé.
        return ConcurrencySafe::retryOnDuplicate(function () {
            return DB::transaction(function () {
                $invoice = Invoice::create([
                    'shop_id' => $this->shop_id,
                    'customer_id' => $this->customer_id,
                    'user_id' => $this->user_id,
                    'invoice_date' => now()->toDateString(),
                    'due_date' => now()->addDays(30)->toDateString(),
                    'status' => 'draft',
                    'subtotal' => $this->subtotal,
                    'tax_amount' => $this->tax_amount,
                    'total' => $this->total,
                    'notes' => $this->notes,
                    'recurring_invoice_id' => $this->id,
                ]);

                foreach ($this->items as $item) {
                    \App\Models\InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'product_id' => $item->product_id,
                        'product_name' => $item->product_name,
                        'description' => $item->description,
                        'quantity' => $item->quantity,
                        'unit_price' => $item->unit_price,
                        'tax_rate' => $item->tax_rate,
                        'discount_amount' => $item->discount_amount,
                    ]);
                }

                $this->update([
                    'last_generated_at' => now(),
                    'next_invoice_date' => $this->calculateNextInvoiceDate(),
                ]);

                return $invoice;
            });
        });
    }

    public function calculateNextInvoiceDate()
    {
        return match($this->frequency) {
            'monthly' => $this->next_invoice_date->addMonth(),
            'quarterly' => $this->next_invoice_date->addQuarters(1),
            'semi-annual' => $this->next_invoice_date->addMonths(6),
            'annual' => $this->next_invoice_date->addYear(),
        };
    }

    /** Un cycle arrêté est soit en pause, soit arrivé à sa date de fin. */
    public function getStatusAttribute(): string
    {
        return match (true) {
            (bool) $this->is_active => 'active',
            $this->end_date !== null && $this->end_date->isBefore(today()) => 'ended',
            default => 'inactive',
        };
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeExpired($query)
    {
        return $query->whereNotNull('end_date')
            ->where('end_date', '<', now());
    }
}
