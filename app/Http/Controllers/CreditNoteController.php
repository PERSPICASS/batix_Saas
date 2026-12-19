<?php

namespace App\Http\Controllers;

use App\Rules\QuantityForProduct;
use App\Models\CreditNote;
use App\Models\CustomerCredit;
use App\Models\Invoice;
use App\Services\ActivityLogger;
use App\Services\DocumentPdf;
use App\Services\Fne\FneDisplay;
use App\Services\StockMovementService;
use App\Support\ConcurrencySafe;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * L'avoir : le seul chemin pour corriger une facture émise.
 *
 * Volontairement sans edit(), update() ni destroy(), à l'image de SaleController — un
 * avoir est lui-même une pièce comptable. Se tromper dans un avoir se corrige en émettant
 * une facture, jamais en réécrivant l'avoir.
 */
class CreditNoteController extends Controller
{
    public function index(Request $request): Response
    {
        $shopIds = Auth::user()->accessibleShopsQuery()->pluck('id');

        $query = CreditNote::whereIn('shop_id', $shopIds)
            ->with(['invoice:id,invoice_number', 'customer:id,name', 'shop:id,name'])
            ->latest('id');

        // Filtre exact, pour le bouton « Avoirs » de la liste des factures : passer par la
        // recherche textuelle sur le numéro attraperait aussi les avoirs d'une facture au
        // numéro voisin, INV-...0001 étant un préfixe de INV-...00010.
        if ($invoiceId = $request->input('invoice_id')) {
            $query->where('invoice_id', $invoiceId);
        }

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->whereContains('credit_note_number', $search)
                    ->orWhereHas('customer', fn ($c) => $c->whereContains('name', $search))
                    ->orWhereHas('invoice', fn ($i) => $i->whereContains('invoice_number', $search));
            });
        }

        return Inertia::render('CreditNotes/Index', [
            'creditNotes' => $query->paginate(20)->withQueryString(),
            'filters' => $request->only(['search', 'invoice_id']),
        ]);
    }

    public function create(string $code_user, Invoice $invoice): Response
    {
        $this->authorizeInvoice($invoice);

        abort_unless($invoice->isCreditable(), 403, "Cette facture n'est pas créditable.");

        $invoice->load('items', 'customer');

        return Inertia::render('CreditNotes/Create', [
            'invoice' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status,
                'total' => $invoice->total,
                'credited_total' => $invoice->creditedTotal(),
                'net_total' => $invoice->netTotal(),
                'customer' => $invoice->customer->only(['id', 'name']),
                // Remettre en stock n'a de sens que si la facture l'avait sorti.
                'stock_released' => $invoice->stock_released_at !== null,
                // On n'expose que les lignes encore créditables, avec leur reste : le
                // formulaire ne peut donc pas proposer de créditer ce qui l'a déjà été.
                'items' => $invoice->items
                    ->filter(fn ($item) => $item->quantityCreditable() > 0)
                    ->map(fn ($item) => [
                        'id' => $item->id,
                        'product_name' => $item->product_name,
                        'quantity' => $item->quantity,
                        'quantity_credited' => $item->quantityCredited(),
                        'quantity_creditable' => $item->quantityCreditable(),
                        // Le prix réellement facturé (remises déduites), HT puis TTC : c'est ce
                        // que l'avoir créditera, et ce que l'écran doit annoncer.
                        'unit_price' => round($item->creditableUnitPrice(), 2),
                        'unit_price_incl_tax' => round($item->creditableUnitPrice() * (1 + (float) $item->tax_rate / 100), 2),
                        'tax_rate' => $item->tax_rate,
                    ])
                    ->values(),
            ],
        ]);
    }

    public function store(Request $request, string $code_user, Invoice $invoice)
    {
        $this->authorizeInvoice($invoice);

        if (!$invoice->isCreditable()) {
            return back()->with('error', "Cette facture n'est pas créditable.");
        }

        // L'avoir FNE se fait sur les identifiants DGI de la facture et de ses lignes : tant
        // que la facture n'est pas certifiée, ils n'existent pas.
        if ($invoice->fneEngaged() && $invoice->fne_status !== 'certified') {
            return back()->with('error', "Cette facture attend encore sa certification FNE : l'avoir pourra être émis une fois celle-ci obtenue.");
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:255',
            'notes' => 'nullable|string',
            'restock' => 'boolean',
            // Facture déjà payée : il faut dire ce que devient l'argent du client. Sur une
            // facture non payée, l'avoir baisse la somme due et il n'y a rien à rendre.
            'settlement' => [Rule::requiredIf($invoice->status === 'paid'), 'nullable', Rule::in(CreditNote::SETTLEMENTS)],
            'refund_method' => ['required_if:settlement,refund', 'nullable', Rule::in(CreditNote::REFUND_METHODS)],
            'items' => 'required|array|min:1',
            'items.*.invoice_item_id' => 'required|integer',
            'items.*.quantity' => ['required', 'numeric', 'gt:0', new QuantityForProduct],
        ], [
            'settlement.required' => 'Cette facture est déjà payée : choisissez entre le crédit du client et le remboursement.',
            'refund_method.required_if' => 'Indiquez comment le client a été remboursé.',
        ]);

        // Les lignes de la facture, indexées : c'est la facture qui fait foi sur le prix
        // et la quantité créditable, jamais ce que le client envoie.
        $invoiceItems = $invoice->items()->with('invoice', 'product')->get()->keyBy('id');

        $lines = [];

        foreach ($validated['items'] as $index => $line) {
            $item = $invoiceItems->get($line['invoice_item_id']);

            // Une ligne d'une autre facture n'a rien à faire ici : ce serait créditer un
            // document qu'on n'a pas ouvert.
            if (!$item) {
                throw ValidationException::withMessages([
                    "items.{$index}.invoice_item_id" => "Cette ligne n'appartient pas à la facture.",
                ]);
            }

            $creditable = $item->quantityCreditable();

            if ($line['quantity'] > $creditable) {
                throw ValidationException::withMessages([
                    "items.{$index}.quantity" => $creditable === 0
                        ? 'Cette ligne est déjà intégralement créditée.'
                        : "Quantité créditable maximale : {$creditable}.",
                ]);
            }

            // Au prix réellement facturé : remise de la ligne et part de la remise de la
            // facture déduites (InvoiceItem::creditableUnitPrice).
            $unitPrice = $item->creditableUnitPrice();
            $lines[] = [
                'invoice_item_id' => $item->id,
                'product_name' => $item->product_name,
                'quantity' => $line['quantity'],
                'unit_price' => round($unitPrice, 2),
                'tax_rate' => $item->tax_rate,
                'total' => round($unitPrice * $line['quantity'], 2),
            ];
        }

        // Le numéro se déduit du dernier connu : deux avoirs créés au même instant
        // calculeraient le même candidat. Même protection que sur les factures.
        // La marchandise ne revient que si la facture l'avait sortie (stock_released_at).
        $restock = ($validated['restock'] ?? false) && $invoice->stock_released_at !== null;

        $creditNote = ConcurrencySafe::retryOnDuplicate(fn () => DB::transaction(function () use ($invoice, $validated, $lines, $restock, $invoiceItems) {
            // Un double clic ne doit pas créditer le client deux fois, et la facture a pu
            // être payée ou annulée depuis l'ouverture de l'écran : on relit sous verrou.
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== $invoice->status) {
                throw ValidationException::withMessages(['items' => 'Le statut de la facture vient de changer : rechargez la page.']);
            }
            foreach ($lines as $line) {
                if ($line['quantity'] > $invoiceItems->get($line['invoice_item_id'])->quantityCreditable()) {
                    throw ValidationException::withMessages(['items' => 'Un avoir vient déjà d\'être émis sur cette facture : rechargez la page.']);
                }
            }

            $settlement = $locked->status === 'paid' ? $validated['settlement'] : null;

            $creditNote = CreditNote::create([
                'shop_id' => $invoice->shop_id,
                'invoice_id' => $invoice->id,
                'customer_id' => $invoice->customer_id,
                'user_id' => Auth::id(),
                'credit_note_date' => now()->toDateString(),
                'reason' => $validated['reason'],
                'notes' => $validated['notes'] ?? null,
                'restocked' => $restock,
                'settlement' => $settlement,
                'refund_method' => $settlement === 'refund' ? $validated['refund_method'] : null,
            ]);

            foreach ($lines as $line) {
                $creditNote->items()->create($line);
            }

            $creditNote->calculateTotals();

            if ($settlement === 'customer_credit' && (float) $creditNote->total > 0) {
                CustomerCredit::create([
                    'shop_id' => $invoice->shop_id,
                    'customer_id' => $invoice->customer_id,
                    'user_id' => Auth::id(),
                    'credit_note_id' => $creditNote->id,
                    'amount' => $creditNote->total,
                    'type' => 'credit_note',
                    'notes' => "Avoir {$creditNote->credit_note_number} sur la facture {$invoice->invoice_number}",
                ]);
            }

            if ($restock) {
                foreach ($lines as $line) {
                    $product = $invoiceItems->get($line['invoice_item_id'])?->product;
                    // Bornée à la boutique de la facture, comme Invoice::releaseStock.
                    if ($product && (int) $product->shop_id === (int) $invoice->shop_id) {
                        StockMovementService::recordCreditNoteReturn($product, $line['quantity'], $invoice->shop_id, $creditNote, $creditNote->credit_note_number);
                    }
                }
            }

            return $creditNote;
        }));

        if ($invoice->fne_status === 'certified') {
            $creditNote->queueFneCertification();
        }

        ActivityLogger::created($creditNote, $creditNote->credit_note_number);

        return redirect()
            ->route('credit-notes.show', ['code_user' => $code_user, 'credit_note' => $creditNote->id])
            ->with('success', "Avoir {$creditNote->credit_note_number} émis.");
    }

    public function show(string $code_user, CreditNote $creditNote): Response
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $creditNote->shop_id)->exists()) {
            abort(403);
        }

        $creditNote->load(['items', 'invoice', 'customer', 'shop', 'user:id,name']);

        return Inertia::render('CreditNotes/Show', [
            'creditNote' => $creditNote,
            'fne' => FneDisplay::for($creditNote),
        ]);
    }

    public function pdf(string $code_user, CreditNote $creditNote, DocumentPdf $pdf)
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $creditNote->shop_id)->exists()) {
            abort(403);
        }

        return $pdf->forCreditNote($creditNote)->stream("Avoir-{$creditNote->credit_note_number}.pdf");
    }

    /**
     * Même règle que pour la facture (InvoiceController::retryFne) : une incertitude ne se
     * relance qu'après vérification sur l'espace FNE.
     */
    public function retryFne(Request $request, string $code_user, CreditNote $creditNote)
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $creditNote->shop_id)->exists()) {
            abort(403);
        }

        if (!$creditNote->fneRetryable()) {
            return back()->with('error', "Cet avoir n'est pas en attente d'une relance FNE.");
        }

        if ($creditNote->fne_status === 'uncertain') {
            $request->validate(['confirmed' => 'accepted'], [
                'confirmed.accepted' => "Confirmez que l'avoir n'apparaît pas sur votre espace FNE.",
            ]);
        }

        $creditNote->queueFneCertification();

        return back()->with('success', 'Certification FNE relancée.');
    }

    private function authorizeInvoice(Invoice $invoice): void
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $invoice->shop_id)->exists()) {
            abort(403);
        }
    }
}
