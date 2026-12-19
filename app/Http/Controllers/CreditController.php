<?php

namespace App\Http\Controllers;

use App\Support\PaymentMethod;
use App\Support\Receivables;
use App\Models\Invoice;
use App\Models\Sale;
use App\Services\ActivityLogger;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CreditController extends Controller
{
    /**
     * Vue principale des créances
     */
    public function index(Request $request): Response
    {
        $user         = Auth::user();
        $activeShopId = get_active_shop_id();
        $shopId       = $request->input('shop_id');
        $search       = $request->input('search');
        $sort         = $request->input('sort', 'overdue_first'); // overdue_first | amount_desc | date_asc
        $status       = $request->input('status'); // overdue | due_soon | all

        $shops   = $user->accessibleShops();
        $shopIds = $shops->pluck('id');

        // Base : ventes avec un reste > 0, non annulées
        $query = $this->owedSales($shopIds->all(), $activeShopId ?: $shopId)->with(['shop', 'customer', 'user']);
        $invoiceQuery = $this->owedInvoices($shopIds->all(), $activeShopId ?: $shopId)->with(['shop', 'customer']);

        // Recherche client / ticket
        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereContains('ticket_number', $search)
                  ->orWhereHas('customer', fn($c) => $c->whereContains('name', $search)
                      ->orWhereContains('phone', $search));
            });
            $invoiceQuery->where(function ($q) use ($search) {
                $q->whereContains('invoice_number', $search)
                  ->orWhereHas('customer', fn($c) => $c->whereContains('name', $search)
                      ->orWhereContains('phone', $search));
            });
        }

        // Filtre statut
        $todayDate = Carbon::today();
        $soonDate  = Carbon::today()->addDays(7);

        if ($status === 'overdue') {
            $query->where('credit_due_date', '<', $todayDate)
                  ->whereNotNull('credit_due_date');
            $invoiceQuery->overdue();
        } elseif ($status === 'due_soon') {
            $query->whereBetween('credit_due_date', [$todayDate, $soonDate]);
            $invoiceQuery->whereBetween('due_date', [$todayDate, $soonDate]);
        } elseif ($status === 'no_date') {
            $query->whereNull('credit_due_date');
            // Sans échéance, une facture ancienne est déjà « en retard » : pas dans les deux.
            $invoiceQuery->whereNull('due_date')->whereNotIn('invoices.id', Invoice::overdue()->select('id'));
        }

        // Tri — dates passées en paramètres et « IS NULL » en tête : valable sur toutes les bases.
        $nullsLast = 'credit_due_date IS NULL, credit_due_date ASC';

        match ($sort) {
            'amount_desc'   => $query->orderBy('remaining_amount', 'desc'),
            'amount_asc'    => $query->orderBy('remaining_amount', 'asc'),
            'date_asc'      => $query->orderByRaw($nullsLast),
            'date_desc'     => $query->orderBy('credit_due_date', 'desc'),
            'oldest'        => $query->orderBy('sale_date', 'asc'),
            default         => $query->orderByRaw("
                    CASE
                    WHEN credit_due_date IS NOT NULL AND credit_due_date < ? THEN 0
                    WHEN credit_due_date IS NOT NULL AND credit_due_date <= ? THEN 1
                    WHEN credit_due_date IS NOT NULL THEN 2
                    ELSE 3
                END, {$nullsLast}
            ", [$todayDate->toDateString(), $soonDate->toDateString()]),
        };

        $credits = $query->paginate(25)->withQueryString()->through(fn($sale) => [
            'id'               => $sale->id,
            'ticket_number'    => $sale->ticket_number,
            'sale_date'        => $sale->sale_date->format('Y-m-d'),
            'customer'         => $sale->customer ? [
                'id'    => $sale->customer->id,
                'name'  => $sale->customer->name,
                'phone' => $sale->customer->phone ?? null,
                'email' => $sale->customer->email ?? null,
            ] : null,
            'shop'             => ['id' => $sale->shop->id, 'name' => $sale->shop->name],
            'total'            => $sale->total,
            'amount_paid'      => $sale->amount_paid,
            'remaining_amount' => $sale->remaining_amount,
            'credit_due_date'  => $sale->credit_due_date
                ? Carbon::parse($sale->credit_due_date)->format('Y-m-d')
                : null,
            'overdue'          => $sale->credit_due_date
                && Carbon::parse($sale->credit_due_date)->isPast(),
            'due_soon'         => $sale->credit_due_date
                && !Carbon::parse($sale->credit_due_date)->isPast()
                && Carbon::parse($sale->credit_due_date)->lte($soonDate),
            'days_overdue'     => $sale->credit_due_date && Carbon::parse($sale->credit_due_date)->isPast()
                ? $todayDate->diffInDays(Carbon::parse($sale->credit_due_date))
                : null,
            'days_until_due'   => $sale->credit_due_date && Carbon::parse($sale->credit_due_date)->isFuture()
                ? $todayDate->diffInDays(Carbon::parse($sale->credit_due_date))
                : null,
            'notes'            => $sale->notes,
        ]);

        // ── KPIs ────────────────────────────────────────────────────────────
        $kpiBase = $this->owedSales($shopIds->all(), $activeShopId);
        $kpiInvoices = $this->owedInvoices($shopIds->all(), $activeShopId);

        $invoices = $invoiceQuery
            ->select('invoices.*')->selectRaw(Receivables::INVOICE_OWED.' AS owed')
            ->orderByRaw('COALESCE(invoices.due_date, invoices.invoice_date)')->orderBy('invoices.id')
            ->paginate(25, ['*'], 'invoices_page')->withQueryString()->through(fn ($invoice) => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'invoice_date' => $invoice->invoice_date->format('Y-m-d'),
                'due_date' => $invoice->due_date?->format('Y-m-d'),
                'customer' => ['name' => $invoice->customer->name, 'phone' => $invoice->customer->phone],
                'shop' => $invoice->shop->name,
                'total' => (float) $invoice->total,
                'remaining_amount' => round((float) $invoice->owed, 2),
                'overdue' => $invoice->is_overdue,
            ]);

        $kpis = [
            'total_remaining'   => round((clone $kpiBase)->sum('remaining_amount') + Receivables::invoicesOwed(clone $kpiInvoices), 2),
            'total_count'       => (clone $kpiBase)->count() + (clone $kpiInvoices)->count(),
            'overdue_remaining' => round((clone $kpiBase)
                ->where('credit_due_date', '<', $todayDate)
                ->whereNotNull('credit_due_date')
                ->sum('remaining_amount') + Receivables::invoicesOwed((clone $kpiInvoices)->overdue()), 2),
            'overdue_count'     => (clone $kpiBase)
                ->where('credit_due_date', '<', $todayDate)
                ->whereNotNull('credit_due_date')
                ->count() + (clone $kpiInvoices)->overdue()->count(),
            'due_soon_count'    => (clone $kpiBase)
                ->whereBetween('credit_due_date', [$todayDate, $soonDate])
                ->count() + (clone $kpiInvoices)->whereBetween('due_date', [$todayDate, $soonDate])->count(),
            'no_date_count'     => (clone $kpiBase)
                ->whereNull('credit_due_date')
                ->count() + (clone $kpiInvoices)->whereNull('due_date')->whereNotIn('invoices.id', Invoice::overdue()->select('id'))->count(),
        ];

        return Inertia::render('Sales/Credits', [
            'credits' => $credits,
            'invoices' => $invoices,
            'canViewInvoices' => $user->hasPermission('invoices', 'view'),
            'shops'   => $shops,
            'kpis'    => $kpis,
            'filters' => [
                'search'  => $search,
                'shop_id' => $shopId,
                'sort'    => $sort,
                'status'  => $status,
            ],
        ]);
    }

    /** Un caissier ne voit que ses propres ventes et factures, à l'écran comme dans l'export. */
    private function owedSales(array $shopIds, int|string|null $shopId): Builder
    {
        return $this->restrict(Receivables::sales($shopIds), 'sales', $shopId);
    }

    private function owedInvoices(array $shopIds, int|string|null $shopId): Builder
    {
        return $this->restrict(Receivables::invoices($shopIds), 'invoices', $shopId);
    }

    private function restrict(Builder $query, string $table, int|string|null $shopId): Builder
    {
        $user = Auth::user();

        return $query
            ->when($shopId, fn ($q) => $q->where("{$table}.shop_id", $shopId))
            ->when(in_array($user->role, ['cashier', 'caisse', 'employee'], true), fn ($q) => $q->where("{$table}.user_id", $user->id));
    }

    /**
     * Enregistrer un paiement partiel ou total depuis la vue créances
     */
    public function pay(Request $request, string $code_user, Sale $sale)
    {
        $user = Auth::user();

        if (!$user->accessibleShopsQuery()->where('id', $sale->shop_id)->exists()) {
            abort(403);
        }

        $validated = $request->validate([
            'amount'          => 'required|numeric|min:0.01',
            'payment_method'  => ['required', PaymentMethod::moneyRule()],
            'notes'           => 'nullable|string|max:500',
            'new_due_date'    => 'nullable|date|after_or_equal:today',
        ]);

        $result = DB::transaction(function () use ($sale, $validated) {
            // Reverrouiller et relire le solde à l'intérieur de la transaction : deux
            // encaissements soumis au même instant ne doivent pas tous deux passer la
            // vérification sur la base d'un solde périmé (double encaissement).
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->remaining_amount <= 0) {
                return ['error' => 'Cette vente n\'a pas de reste à payer.'];
            }

            if ($validated['amount'] > $sale->remaining_amount) {
                return ['error' => 'Le montant dépasse le reste dû (' . number_format($sale->remaining_amount, 0, ',', ' ') . ' FCFA).'];
            }

            $newRemaining = round($sale->remaining_amount - $validated['amount'], 2);
            $note = "[Relance " . now()->format('d/m/Y') . ": +"
                . number_format($validated['amount'], 0, ',', ' ')
                . " FCFA via " . $validated['payment_method'] . "]";

            if (!empty($validated['notes'])) {
                $note .= " — " . $validated['notes'];
            }

            $sale->payments()->create([
                'shop_id' => $sale->shop_id,
                'user_id' => Auth::id(),
                'method'  => $validated['payment_method'],
                'amount'  => $validated['amount'],
                'kind'    => 'credit_repayment',
            ]);

            $sale->update([
                'amount_paid'      => $sale->amount_paid + $validated['amount'],
                'remaining_amount' => $newRemaining,
                'status'           => $newRemaining <= 0 ? 'completed' : 'pending',
                'credit_due_date'  => $validated['new_due_date'] ?? $sale->credit_due_date,
                'notes'            => $sale->notes ? $sale->notes . "\n" . $note : $note,
            ]);

            \App\Services\LoyaltyService::sync($sale, 'Paiement du crédit');

            return ['sale' => $sale, 'newRemaining' => $newRemaining];
        });

        if (isset($result['error'])) {
            return back()->with('error', $result['error']);
        }

        $sale = $result['sale'];
        $newRemaining = $result['newRemaining'];

        ActivityLogger::message('credit_payment', 'credit_payment', [
            'amount' => number_format($validated['amount'], 0, ',', ' ') . ' FCFA',
            'ticket' => $sale->ticket_number,
        ], $sale, [
            'amount' => $validated['amount'],
            'remaining' => $newRemaining,
            'payment_method' => $validated['payment_method'],
        ]);

        $msg = $newRemaining <= 0
            ? '✅ Créance soldée ! Paiement complet enregistré.'
            : '💳 Paiement enregistré. Reste : ' . number_format($newRemaining, 0, ',', ' ') . ' FCFA';

        return back()->with('success', $msg);
    }

    /**
     * Mettre à jour la date d'échéance d'une créance
     */
    public function updateDueDate(Request $request, string $code_user, Sale $sale)
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $sale->shop_id)->exists()) {
            abort(403);
        }

        $validated = $request->validate([
            'credit_due_date' => 'nullable|date',
        ]);

        $sale->update(['credit_due_date' => $validated['credit_due_date']]);

        return back()->with('success', 'Échéance mise à jour.');
    }

    /**
     * Export CSV des créances
     */
    public function export(Request $request, string $code_user): StreamedResponse
    {
        $user         = Auth::user();
        $activeShopId = get_active_shop_id();
        $shopIds      = $user->accessibleShops()->pluck('id');

        $credits = $this->owedSales($shopIds->all(), $activeShopId)->with(['shop', 'customer'])
            ->orderByRaw('credit_due_date IS NULL, credit_due_date ASC')
            ->get();
        $invoices = $this->owedInvoices($shopIds->all(), $activeShopId)->with(['shop', 'customer'])
            ->select('invoices.*')->selectRaw(Receivables::INVOICE_OWED.' AS owed')
            ->orderByRaw('COALESCE(invoices.due_date, invoices.invoice_date)')
            ->get();

        $filename = 'creances_' . now()->format('Ymd_His') . '.csv';

        return response()->streamDownload(function () use ($credits, $invoices) {
            $handle = fopen('php://output', 'w');
            fputs($handle, "\xEF\xBB\xBF"); // BOM UTF-8 pour Excel

            fputcsv($handle, [
                'Ticket / Facture', 'Date', 'Client', 'Téléphone', 'Boutique',
                'Total', 'Payé', 'Reste à payer', 'Échéance', 'Statut', 'Notes'
            ], ';');

            foreach ($credits as $sale) {
                $today = Carbon::today();
                $dueDate = $sale->credit_due_date ? Carbon::parse($sale->credit_due_date) : null;
                $status = 'En cours';
                if ($dueDate && $dueDate->lt($today)) {
                    $status = 'En retard (' . (int) $today->diffInDays($dueDate, true) . 'j)';
                } elseif ($dueDate && $dueDate->lte($today->copy()->addDays(7))) {
                    $status = 'Échéance proche';
                }

                fputcsv($handle, [
                    $sale->ticket_number,
                    $sale->sale_date->format('d/m/Y'),
                    $sale->customer?->name ?? 'Client anonyme',
                    $sale->customer?->phone ?? '',
                    $sale->shop->name,
                    number_format($sale->total, 0, ',', ' '),
                    number_format($sale->amount_paid, 0, ',', ' '),
                    number_format($sale->remaining_amount, 0, ',', ' '),
                    $dueDate?->format('d/m/Y') ?? '',
                    $status,
                    $sale->notes ?? '',
                ], ';');
            }

            foreach ($invoices as $invoice) {
                fputcsv($handle, [
                    $invoice->invoice_number,
                    $invoice->invoice_date->format('d/m/Y'),
                    $invoice->customer->name,
                    $invoice->customer->phone ?? '',
                    $invoice->shop->name,
                    number_format($invoice->total, 0, ',', ' '),
                    // Un avoir n'est pas un paiement, mais il réduit d'autant ce qui reste dû.
                    number_format($invoice->total - $invoice->owed, 0, ',', ' '),
                    number_format($invoice->owed, 0, ',', ' '),
                    $invoice->due_date?->format('d/m/Y') ?? '',
                    $invoice->is_overdue ? 'En retard' : 'En cours',
                    $invoice->notes ?? '',
                ], ';');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }
}
