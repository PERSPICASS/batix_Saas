<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\CashRegister;
use App\Models\HeldSale;
use App\Models\RegisterSession;
use App\Support\PaymentMethod;
use App\Rules\QuantityForProduct;
use App\Support\Unit;
use App\Exports\SalesLinesExport;
use App\Models\Customer;
use App\Models\Preorder;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleReturn;
use App\Services\ActivityLogger;
use App\Services\LoyaltyService;
use App\Services\ManagerApproval;
use App\Services\SaleCreationService;
use App\Services\SaleExchangeService;
use App\Services\SaleReturnService;
use App\Models\CustomerCredit;
use App\Services\DocumentLink;
use App\Services\DocumentPdf;
use App\Services\StockMovementService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SaleController extends Controller
{
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $activeShopId = get_active_shop_id();
        $shops   = $user->accessibleShops();
        $shopIds = $shops->pluck('id');

        $query = $this->filteredSalesQuery($request)
            ->with(['shop', 'user', 'customer'])
            ->orderBy('sale_date', 'desc');

        $sales = $query->paginate(20)->withQueryString();

        // Calculer les statistiques en fonction de la boutique active
        $statsQuery = Sale::where('status', 'completed')
            ->whereIn('shop_id', $shopIds);

        // Requête séparée pour les créances (pending avec remaining_amount > 0)
        $creditQuery = Sale::whereIn('status', ['pending', 'completed'])
            ->where('remaining_amount', '>', 0)
            ->whereIn('shop_id', $shopIds);

        // Les caissiers ne voient que leurs propres stats
        if (in_array($user->role, ['cashier', 'caisse', 'employee'])) {
            $statsQuery->where('user_id', $user->id);
            $creditQuery->where('user_id', $user->id);
        }

        if ($activeShopId) {
            $statsQuery->where('shop_id', $activeShopId);
            $creditQuery->where('shop_id', $activeShopId);
        }

        $stats = [
            'total_revenue'          => $statsQuery->sum('total'),
            'total_sales'            => $statsQuery->count(),
            'total_credit_remaining' => $creditQuery->sum('remaining_amount'),
            'total_credit_sales'     => $creditQuery->count(),
        ];

        return Inertia::render('Sales/Index', [
            'sales'   => $sales,
            'shops'   => $shops,
            'filters' => $request->only(['search', 'status', 'shop_id', 'payment_method', 'date_from', 'date_to', 'credit_only']),
            'stats'   => $stats,
        ]);
    }

    /**
     * Les lignes des ventes filtrées, une par article vendu, en Excel. Réservé aux
     * super_admin et admin ; « Du » est obligatoire, « Au » facultatif (sans lui, comme la
     * liste, pas de borne de fin : le fichier va jusqu'à aujourd'hui). Mêmes filtres et
     * même périmètre de boutiques que la liste : le fichier ne peut pas contenir une vente
     * que la page ne montrerait pas.
     */
    public function export(Request $request): BinaryFileResponse
    {
        abort_unless(Auth::user()->isAccountAdmin(), 403);

        $validated = $request->validate([
            'date_from' => ['required', 'date'],
            'date_to'   => ['nullable', 'date', 'after_or_equal:date_from'],
        ]);

        $saleIds = $this->filteredSalesQuery($request)->select('id');

        $from = Carbon::parse($validated['date_from'])->format('Y-m-d');
        $to   = Carbon::parse($validated['date_to'] ?? 'today')->format('Y-m-d');

        return Excel::download(new SalesLinesExport($saleIds), "ventes_{$from}_{$to}.xlsx");
    }

    /**
     * Les ventes que la liste montre : boutiques accessibles, ses propres ventes pour un
     * caissier, puis les filtres de la page. Partagé par la liste et l'export.
     */
    private function filteredSalesQuery(Request $request): Builder
    {
        $user = Auth::user();
        $activeShopId = get_active_shop_id();
        $shopId        = $request->input('shop_id');
        $status        = $request->input('status');
        $search        = $request->input('search');
        $paymentMethod = $request->input('payment_method');
        $dateFrom      = $request->input('date_from');
        $dateTo        = $request->input('date_to');
        $creditOnly    = $request->boolean('credit_only');

        $query = Sale::query()->whereIn('shop_id', $user->accessibleShops()->pluck('id'));

        // Les caissiers ne voient que leurs propres ventes
        if (in_array($user->role, ['cashier', 'caisse', 'employee'])) {
            $query->where('user_id', $user->id);
        }

        // Filtrer par boutique active si sélectionnée
        if ($activeShopId) {
            $query->where('shop_id', $activeShopId);
        } elseif ($shopId) {
            $query->where('shop_id', $shopId);
        }

        if ($status) {
            $query->where('status', $status);
        } else {
            // Par défaut : masquer les ventes annulées
            $query->where('status', '!=', 'cancelled');
        }

        if ($paymentMethod) {
            $query->where('payment_method', $paymentMethod);
        }

        if ($search) {
            $query->where(function ($q) use ($search) {
                $q->whereContains('ticket_number', $search)
                  ->orWhereHas('customer', fn($c) => $c->whereContains('name', $search));
            });
        }

        if ($dateFrom) {
            $query->whereDate('sale_date', '>=', $dateFrom);
        }

        if ($dateTo) {
            $query->whereDate('sale_date', '<=', $dateTo);
        }

        if ($creditOnly) {
            $query->where('remaining_amount', '>', 0);
        }

        return $query;
    }

    public function create(Request $request): Response
    {
        $activeShopId = get_active_shop_id();

        if (!$activeShopId) {
            return redirect()->route('shops.index')
                ->with('error', 'Veuillez sélectionner une boutique active.');
        }

        $shops = Auth::user()->accessibleShops();

        // The POS ships its whole catalogue (local search + offline cache), so only
        // the columns Sales/Create.tsx reads: full models made it ~1 KB per product
        // (3 MB of HTML for 3 000 products), a heavy load on a mobile connection.
        // Le solde d'avoir de chaque client : la caisse propose de l'utiliser dès qu'on
        // choisit un client qui en a.
        // Et son solde de points de fidélité.
        $customers = Customer::where('shop_id', $activeShopId)
            ->withSum('credits as credit_balance', 'amount')
            ->withSum('loyaltyMovements as loyalty_points', 'points')
            ->get(['id', 'name'])
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name,
                'credit_balance' => round((float) $c->credit_balance, 2),
                'loyalty_points' => (int) $c->loyalty_points,
            ]);

        $posColumns = ['id', 'parent_id', 'name', 'sku', 'barcode', 'category_id', 'image', 'selling_price', 'tax_rate', 'stock_quantity', 'track_stock', 'min_stock_alert', 'unit', 'has_variations'];

        $products = Product::where('shop_id', $activeShopId)
            ->where('is_active', true)
            ->whereNull('parent_id')
            ->with(['variations' => fn($q) => $q->where('is_active', true)->orderBy('name')->select($posColumns)])
            ->get($posColumns);

        $preorder = null;
        if ($request->filled('preorder_id')) {
            $preorderModel = Preorder::where('shop_id', $activeShopId)
                ->find($request->input('preorder_id'));

            if ($preorderModel) {
                $preorder = [
                    'id'             => $preorderModel->id,
                    'customer_id'    => $preorderModel->customer_id,
                    'product_id'     => $preorderModel->product_id,
                    'quantity'       => $preorderModel->quantity_ordered,
                    'unit_price'     => (float) $preorderModel->unit_price,
                    'deposit_amount' => (float) $preorderModel->deposit_amount,
                ];
            }
        }

        return Inertia::render('Sales/Create', [
            'shops' => $shops,
            'customers' => $customers,
            'products' => $products,
            // Les pastilles de la caisse : seulement les catégories qui ont un produit en vente.
            'categories' => Category::visibleTo(Auth::user())
                ->whereIn('id', $products->pluck('category_id')->filter()->unique())
                ->orderBy('order')->orderBy('name')
                ->get(['id', 'name']),
            'preorder' => $preorder,
            'registers' => CashRegister::where('shop_id', $activeShopId)->where('is_active', true)
                ->with('openSession:id,cash_register_id,opened_by_name,opened_at')
                ->orderBy('name')->get(['id', 'name'])
                ->map(fn ($r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'open_by' => $r->openSession?->opened_by_name,
                ]),
            'session' => ($session = RegisterSession::openFor(Auth::user()))
                ? app(CashRegisterController::class)->summary($session->load(['register:id,name', 'shop:id,currency']))
                : null,
            'heldSales' => HeldSale::where('shop_id', $activeShopId)->latest()
                ->get(['id', 'label', 'total', 'customer_id', 'cart', 'user_id', 'created_at']),
            // Chargé à la demande (« Ventes de la session ») : pas à chaque ouverture.
            'sessionSales' => Inertia::optional(fn () => $session
                ? $session->sales()->with('payments:id,sale_id,method,amount')->latest()
                    ->get(['id', 'ticket_number', 'total', 'status', 'payment_method', 'remaining_amount', 'created_at'])
                : []),
            'exchange' => $request->filled('exchange') ? $this->exchangePreview($request, (int) $activeShopId) : null,
            'canReturn' => Auth::user()->hasPermission('returns', 'create'),
            // La remise maximale de ce vendeur, en % sous le prix catalogue ; null = libre.
            'discountCap' => ($capShop = \App\Models\Shop::find($activeShopId))?->max_cashier_discount !== null
                && !Auth::user()->isAccountAdmin() && Auth::user()->role !== 'manager'
                ? (float) $capShop->max_cashier_discount : null,
            // Une remise au-delà du plafond, un retour, une sortie de caisse, une ligne
            // supprimée : validés par un gérant (code PIN) pour ce vendeur.
            'needsApproval' => ManagerApproval::needed(Auth::user()),
            'loyalty' => ($loyaltyShop = \App\Models\Shop::find($activeShopId))?->loyalty_enabled
                ? [
                    'earn_per' => (float) $loyaltyShop->loyalty_earn_per,
                    'point_value' => (float) $loyaltyShop->loyalty_point_value,
                    'min_redeem' => (int) $loyaltyShop->loyalty_min_redeem,
                ]
                : null,
            'receipt' => ($receiptShop = \App\Models\Shop::find($activeShopId))
                ? ['width' => $receiptShop->receipt_width ?? 80, 'auto_print' => $receiptShop->receipt_auto_print ?? true]
                : ['width' => 80, 'auto_print' => true],
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'shop_id'            => 'required|exists:shops,id',
            'customer_id'        => 'nullable|exists:customers,id',
            'payment_method'     => ['required', PaymentMethod::saleRule()],
            'payments'           => 'nullable|array|max:10',
            'payments.*.method'  => ['required', PaymentMethod::moneyRule()],
            'payments.*.amount'  => 'required|numeric|gt:0',
            'payments.*.reference' => 'nullable|string|max:60',
            'amount_paid'        => 'required|numeric|min:0',
            'discount_amount'    => 'nullable|numeric|min:0',
            'credit_due_date'    => 'nullable|date|after_or_equal:today',
            'notes'              => 'nullable|string',
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity'   => ['required', 'numeric', 'gt:0', new QuantityForProduct],
            'items.*.unit_price' => 'required|numeric|min:0',
            'preorder_id'        => 'nullable|exists:preorders,id',
            'store_credit_used'  => 'nullable|numeric|min:0',
            'loyalty_points_used' => 'nullable|integer|min:0',
        ]);

        $shop = Auth::user()->accessibleShopsQuery()->findOrFail($validated['shop_id']);
        $this->requireOpenSession($shop->id);
        // Le prix d'une pré-commande a été négocié en amont : pas de plafond à la caisse.
        if (empty($validated['preorder_id'])) {
            $validated['discount_approved_by'] = $this->enforceDiscountCap($shop, $validated['items'], (float) ($validated['discount_amount'] ?? 0));
        }
        $preorderId = $validated['preorder_id'] ?? null;
        unset($validated['preorder_id']);
        $validated['user_id'] = Auth::id();

        $sale = SaleCreationService::create($validated, $shop);

        ActivityLogger::created($sale, $sale->ticket_number);
        $this->logDiscountApproval($sale);

        if ($preorderId) {
            $preorder = Preorder::where('shop_id', $shop->id)->find($preorderId);
            if ($preorder && !in_array($preorder->status, ['completed', 'cancelled'])) {
                $oldStatus = $preorder->status;
                $preorder->update(['status' => 'completed']);
                ActivityLogger::message(
                    'update',
                    'preorder_completed_by_sale',
                    ['ticket' => $sale->ticket_number],
                    $preorder,
                    ['changes' => ['status' => ['old' => $oldStatus, 'new' => 'completed']]]
                );
            }
        }

        $msg = $sale->remaining_amount > 0
            ? "Vente à crédit enregistrée. Reste à payer : " . number_format($sale->remaining_amount, 0, ',', ' ') . " FCFA"
            : 'Vente enregistrée avec succès.';

        return $this->afterSale($sale, $msg);
    }

    /**
     * Depuis la caisse, on y reste : la vente revient en `lastSale` (monnaie à rendre,
     * ticket à imprimer) et l'écran est prêt pour le client suivant. Ailleurs, la fiche
     * de la vente s'ouvre et s'imprime, comme avant.
     */
    private function afterSale(Sale $sale, string $msg): RedirectResponse
    {
        $codeUser = request()->route('code_user');

        if (request()->boolean('pos')) {
            return redirect()->route('sales.create', ['code_user' => $codeUser])
                ->with('success', $msg)
                ->with('lastSale', [
                    'id' => $sale->id,
                    'ticket_number' => $sale->ticket_number,
                    'total' => (float) $sale->total,
                    'change' => (float) $sale->change_amount,
                    'remaining' => (float) $sale->remaining_amount,
                    'store_credit_kept' => (float) $sale->store_credit_kept,
                    'loyalty_points_earned' => (int) $sale->loyalty_points_earned,
                ]);
        }

        return redirect()->route('sales.show', [
            'code_user' => $codeUser,
            'sale' => $sale->id,
            'print' => '1',
        ])->with('success', $msg);
    }

    /**
     * La remise maximale d'un caissier (réglage de la boutique, vide = pas de limite).
     *
     * Elle se mesure sous le prix catalogue de chaque ligne, quelle que soit la façon de
     * l'obtenir : remise par ligne ou prix modifié à la main (la caisse ne transmet que le
     * prix final). La remise globale de la vente ne peut pas la contourner non plus. Le
     * gérant et l'admin du compte restent libres.
     *
     * @param  array<int, array{product_id: int, quantity: float, unit_price: float}>  $items
     */
    /**
     * @return int|null le gérant qui a validé une remise au-delà du plafond, s'il en a fallu un
     */
    private function enforceDiscountCap(\App\Models\Shop $shop, array $items, float $globalDiscount): ?int
    {
        $user = Auth::user();
        $cap = $shop->max_cashier_discount;
        if ($cap === null || !ManagerApproval::needed($user)) {
            return null;
        }

        $cap = (float) $cap;
        $floor = 1 - $cap / 100;
        $prices = Product::where('shop_id', $shop->id)
            ->whereIn('id', array_column($items, 'product_id'))
            ->pluck('selling_price', 'id');

        $errors = [];
        $listTotal = 0.0;
        $netTotal = 0.0;
        foreach ($items as $i => $item) {
            $list = (float) ($prices[$item['product_id']] ?? 0);
            $listTotal += $list * $item['quantity'];
            $netTotal += $item['unit_price'] * $item['quantity'];
            // Un centime de tolérance : les arrondis d'un pourcentage saisi en caisse.
            if ($list > 0 && $item['unit_price'] < round($list * $floor, 2) - 0.01) {
                $errors["items.{$i}.unit_price"] = "Remise supérieure à {$this->percent($cap)} % sur une ligne : seul un gérant peut l'accorder.";
            }
        }

        if (!$errors && $listTotal > 0 && ($netTotal - $globalDiscount) < round($listTotal * $floor, 2) - 0.01) {
            $errors['discount_amount'] = "Remise totale supérieure à {$this->percent($cap)} % : seul un gérant peut l'accorder.";
        }

        if (!$errors) {
            return null;
        }

        // Le gérant a tapé son code sur la caisse : la remise passe, à son nom.
        $approverId = ManagerApproval::consume(request()->input('approval_token'), $user, $shop->id, 'discount');
        if ($approverId !== null) {
            return $approverId;
        }

        throw ValidationException::withMessages($errors);
    }

    private function logDiscountApproval(Sale $sale): void
    {
        if ($sale->discount_approved_by) {
            ActivityLogger::message('update', 'manager_approved_discount', [
                'ticket' => $sale->ticket_number,
                'manager' => \App\Models\User::find($sale->discount_approved_by)?->name,
            ], $sale);
        }
    }

    private function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    }

    /**
     * Encaisser au comptoir exige une caisse ouverte : la clôture doit pouvoir tout
     * compter. Les ventes hors ligne déjà encaissées, l'API et l'appli mobile ne passent
     * pas par ici et ne sont jamais refusées pour cette raison.
     */
    private function requireOpenSession(int $shopId): void
    {
        if (!RegisterSession::coveringFor(Auth::id(), $shopId)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'register_session' => "Ouvrez la caisse avant d'encaisser.",
            ]);
        }
    }

    /**
     * Valide un échange : les retours sur la vente d'origine et la vente de remplacement,
     * ensemble (cf. SaleExchangeService).
     */
    public function exchange(Request $request, string $code_user, Sale $sale)
    {
        $user = Auth::user();
        if (!$user->hasPermission('returns', 'create')) {
            abort(403, __('errors.permission', ['action' => __('errors.actions.create'), 'module' => 'Retours']));
        }

        $validated = $request->validate([
            'shop_id'               => 'required|exists:shops,id',
            'customer_id'           => 'nullable|exists:customers,id',
            'payment_method'        => ['required', PaymentMethod::saleRule()],
            'payments'              => 'nullable|array|max:10',
            'payments.*.method'     => ['required', PaymentMethod::moneyRule()],
            'payments.*.amount'     => 'required|numeric|gt:0',
            'payments.*.reference' => 'nullable|string|max:60',
            'amount_paid'           => 'required|numeric|min:0',
            'discount_amount'       => 'nullable|numeric|min:0',
            'credit_due_date'       => 'nullable|date|after_or_equal:today',
            'notes'                 => 'nullable|string',
            'items'                 => 'required|array|min:1',
            'items.*.product_id'    => 'required|exists:products,id',
            'items.*.quantity'      => ['required', 'numeric', 'gt:0', new QuantityForProduct],
            'items.*.unit_price'    => 'required|numeric|min:0',
            'store_credit_used'     => 'nullable|numeric|min:0',
            'store_credit_kept'     => 'nullable|numeric|min:0',
            'loyalty_points_used'   => 'nullable|integer|min:0',
            'lines'                 => 'required|array|min:1',
            'lines.*.sale_item_id'  => 'required|integer',
            'lines.*.quantity'      => 'required|numeric|gt:0',
            'lines.*.reason'        => 'required|in:defective,wrong_item,not_satisfied,other',
        ]);

        $shop = $user->accessibleShopsQuery()->findOrFail($validated['shop_id']);
        $this->requireOpenSession($shop->id);
        $validated['discount_approved_by'] = $this->enforceDiscountCap($shop, $validated['items'], (float) ($validated['discount_amount'] ?? 0));
        $lines = $validated['lines'];
        unset($validated['lines']);
        $validated['user_id'] = $user->id;

        $newSale = SaleExchangeService::exchange($sale, $lines, $validated, $shop, $user);

        ActivityLogger::created($newSale, $newSale->ticket_number);
        $this->logDiscountApproval($newSale);

        return $this->afterSale($newSale, "Échange enregistré : la vente {$sale->ticket_number} a été reprise.");
    }

    /**
     * Ce que la caisse doit afficher pour un échange : les articles rendus et l'avoir qu'ils
     * valent, calculés par le serveur avec la même règle que le retour (rien n'est écrit).
     */
    private function exchangePreview(Request $request, int $activeShopId): ?array
    {
        $sale = Sale::with('items.returns', 'customer')->where('shop_id', $activeShopId)->find($request->integer('exchange'));
        if (!$sale || in_array($sale->status, ['cancelled', 'returned'], true)) {
            return null;
        }

        $lines = [];
        $extra = [];
        foreach ((array) $request->input('lines', []) as $line) {
            $item = $sale->items->firstWhere('id', (int) ($line['sale_item_id'] ?? 0));
            if (!$item) {
                continue;
            }
            $available = Unit::round($item->quantity - $item->returns->sum('quantity_returned'));
            $quantity = min(Unit::round((float) ($line['quantity'] ?? 0)), $available);
            if ($quantity <= 0) {
                continue;
            }
            $extra[$item->id] = $quantity;
            $lines[] = [
                'sale_item_id' => $item->id,
                'product_name' => $item->product_name,
                'quantity' => $quantity,
                'reason' => in_array($line['reason'] ?? null, ['defective', 'wrong_item', 'not_satisfied', 'other'], true) ? $line['reason'] : 'other',
            ];
        }

        if ($lines === []) {
            return null;
        }

        $after = SaleReturnService::amountsAfter($sale, $extra);

        return [
            'sale_id' => $sale->id,
            'ticket_number' => $sale->ticket_number,
            'customer_id' => $sale->customer_id,
            'customer_name' => $sale->customer?->name,
            'lines' => $lines,
            // Ce que la boutique devra rendre : la hausse de la « monnaie » de la vente.
            'credit' => round($after['change_amount'] - (float) $sale->change_amount, 2),
        ];
    }

    /**
     * Encaisser tout ou partie du reste dû sur une vente à crédit.
     */
    public function payCredit(Request $request, string $code_user, Sale $sale)
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $sale->shop_id)->exists()) {
            abort(403);
        }

        $validated = $request->validate([
            'payment_amount'  => 'required|numeric|min:0.01',
            'payment_method'  => ['required', PaymentMethod::moneyRule()],
            'notes'           => 'nullable|string',
        ]);

        $result = DB::transaction(function () use ($sale, $validated) {
            // Reverrouiller et relire le solde à l'intérieur de la transaction : deux
            // encaissements soumis au même instant ne doivent pas tous deux passer la
            // vérification sur la base d'un solde périmé (double encaissement).
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();

            // Une vente annulée garde son reste dû en base, mais il n'est plus dû.
            if (in_array($sale->status, ['cancelled', 'returned'], true)) {
                return ['error' => 'Cette vente est annulée ou retournée : aucun paiement ne peut y être enregistré.'];
            }

            if ($sale->remaining_amount <= 0) {
                return ['error' => 'Cette vente n\'a pas de reste à payer.'];
            }

            if ($validated['payment_amount'] > $sale->remaining_amount) {
                return ['error' => 'Le montant dépasse le reste dû (' . number_format($sale->remaining_amount, 0, ',', ' ') . ' FCFA).'];
            }

            $newRemaining = round($sale->remaining_amount - $validated['payment_amount'], 2);

            $sale->payments()->create([
                'shop_id' => $sale->shop_id,
                'user_id' => Auth::id(),
                'method'  => $validated['payment_method'],
                'amount'  => $validated['payment_amount'],
                'kind'    => 'credit_repayment',
            ]);

            $sale->update([
                'amount_paid'      => $sale->amount_paid + $validated['payment_amount'],
                'remaining_amount' => $newRemaining,
                'status'           => $newRemaining <= 0 ? 'completed' : 'pending',
                'notes'            => $sale->notes
                    ? $sale->notes . "\n[Paiement crédit " . now()->format('d/m/Y') . ": " . number_format($validated['payment_amount'], 0, ',', ' ') . " via " . $validated['payment_method'] . "]"
                    : "[Paiement crédit " . now()->format('d/m/Y') . ": " . number_format($validated['payment_amount'], 0, ',', ' ') . " via " . $validated['payment_method'] . "]",
            ]);

            LoyaltyService::sync($sale, 'Paiement du crédit');

            return ['newRemaining' => $newRemaining];
        });

        if (isset($result['error'])) {
            return back()->with('error', $result['error']);
        }

        $msg = $result['newRemaining'] <= 0
            ? 'Vente soldée. Paiement complet enregistré.'
            : 'Paiement partiel enregistré. Reste à payer : ' . number_format($result['newRemaining'], 0, ',', ' ') . ' FCFA';

        return back()->with('success', $msg);
    }

    public function show(string $code_user, Sale $sale)
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $sale->shop_id)->exists()) {
            abort(403);
        }

        $sale->load([
            'shop', 'user', 'customer', 'items.product.parent', 'items.returns', 'returns',
            'exchangedSale:id,ticket_number', 'replacementSales:id,exchanged_sale_id,ticket_number',
            'payments:id,sale_id,method,amount,kind,created_at',
        ]);

        // Enrichir le product_name des anciens items de déclinaisons qui ne l'ont pas encore
        $sale->items->each(function ($item) {
            if ($item->product && $item->product->parent_id && !str_contains($item->product_name, ' › ')) {
                $item->product_name = "{$item->product->parent->name} › {$item->product->name}";
            }
        });

        return Inertia::render('Sales/Show', [
            'sale' => $sale,
            // Lien signé du ticket : c'est lui que le partage WhatsApp transmet, un lien
            // wa.me ne transportant que du texte.
            'shareUrl' => DocumentLink::forSale($sale),
        ]);
    }

    /**
     * Le ticket en PDF, généré à la demande.
     *
     * Rien n'est stocké : une vente est immuable, son rendu est donc reproductible, et un
     * fichier sur disque ne serait qu'un cache à invalider.
     */
    public function pdf(string $code_user, Sale $sale, DocumentPdf $pdf)
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $sale->shop_id)->exists()) {
            abort(403);
        }

        return $pdf->forSale($sale)->stream("Ticket-{$sale->ticket_number}.pdf");
    }

    /** Le ticket en page HTML, que la caisse imprime dans un cadre caché. */
    public function receipt(string $code_user, Sale $sale, DocumentPdf $pdf)
    {
        if (!Auth::user()->accessibleShopsQuery()->where('id', $sale->shop_id)->exists()) {
            abort(403);
        }

        return response($pdf->ticketHtml($sale));
    }

    public function destroy(string $code_user, Sale $sale)
    {
        $user = Auth::user();
        // Le droit d'annuler vient de la permission `sales_delete` (route). Le rôle ne
        // décide que de la portée : hors propriétaire, co-gérant et manager, le jour même.
        $isAdmin = $user->isAccountAdmin() || $user->role === 'manager';

        // Vérifier que la boutique de la vente est accessible par cet utilisateur
        $accessibleShopIds = $user->accessibleShopsQuery()->pluck('id');
        if (!$accessibleShopIds->contains($sale->shop_id)) {
            abort(403);
        }

        // Les non-admins ne peuvent annuler que les ventes du jour
        if (!$isAdmin && !$sale->sale_date->isToday()) {
            return back()->with('error', 'Vous ne pouvez annuler que les ventes du jour. Contactez un administrateur pour les ventes plus anciennes.');
        }

        // Le statut est relu sous verrou : deux annulations soumises au même instant
        // passaient toutes les deux le contrôle et remettaient le stock deux fois.
        $error = DB::transaction(function () use ($sale) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();

            if ($sale->status === 'cancelled') {
                return 'Cette vente est déjà annulée.';
            }

            // Les unités dont le retour est approuvé sont déjà revenues en stock :
            // annuler la vente les y remettait une seconde fois, et la réactiver
            // ensuite retirait du stock des articles que le client avait rendus. On
            // annule donc les retours d'abord, la vente ensuite.
            if ($sale->returns()->exists()) {
                return "Cette vente a des retours : annulez-les d'abord, puis annulez la vente.";
            }

            // Une vente de remplacement a été payée par les articles rendus : l'annuler seule
            // laisserait la vente d'origine reprise sans contrepartie.
            if ($sale->exchanged_sale_id) {
                return "Cette vente vient d'un échange : elle ne peut pas être annulée. Faites un retour sur cette vente si besoin.";
            }

            // L'avoir dépensé sur cette vente revient au client.
            if ((float) $sale->store_credit_used > 0 && $sale->customer_id) {
                CustomerCredit::create([
                    'shop_id' => $sale->shop_id, 'customer_id' => $sale->customer_id, 'user_id' => Auth::id(),
                    'sale_id' => $sale->id, 'amount' => (float) $sale->store_credit_used, 'type' => 'used_reversed',
                    'notes' => "Annulation de la vente {$sale->ticket_number}",
                ]);
            }

            foreach ($sale->items as $item) {
                if ($item->product) {
                    StockMovementService::recordSaleCancellation(
                        $item->product,
                        $item->quantity,
                        $sale->shop_id,
                        $sale
                    );
                }
            }

            $sale->update(['status' => 'cancelled']);

            // Les points dépensés reviennent au client, ceux gagnés lui sont retirés.
            LoyaltyService::refundRedeem($sale);
            LoyaltyService::sync($sale, 'Annulation');

            return null;
        });

        if ($error) {
            return back()->with('error', $error);
        }

        return redirect()->route('sales.index', ['code_user' => $code_user])
            ->with('success', 'Vente ' . $sale->ticket_number . ' annulée avec succès.');
    }

    public function restore(string $code_user, Sale $sale)
    {
        $user = Auth::user();

        // Le droit de réactiver vient de la permission `sales_restore` (route).
        // Vérifier que la boutique est accessible
        $accessibleShopIds = $user->accessibleShopsQuery()->pluck('id');
        if (!$accessibleShopIds->contains($sale->shop_id)) {
            abort(403);
        }

        // Seules les ventes annulées peuvent être réactivées
        if ($sale->status !== 'cancelled') {
            return back()->with('error', 'Seules les ventes annulées peuvent être réactivées.');
        }

        $error = DB::transaction(function () use ($sale) {
            $sale->load('items');

            // Verrouiller les produits concernés et vérifier la disponibilité avant de
            // re-déduire le stock : entre l'annulation et la restauration, une autre vente
            // a pu consommer le stock libéré — sans ce contrôle, la restauration pouvait
            // repasser le stock en négatif.
            $lockedProducts = [];
            $errors = [];

            foreach ($sale->items as $item) {
                if (!$item->product_id) {
                    continue;
                }

                $product = Product::whereKey($item->product_id)->lockForUpdate()->first();

                if (!$product || !$product->track_stock) {
                    continue;
                }

                if ($product->stock_quantity < $item->quantity) {
                    $errors[] = "Stock insuffisant pour « {$product->name} » (disponible : {$product->stock_quantity}, demandé : {$item->quantity}).";
                }

                $lockedProducts[$item->id] = $product;
            }

            // L'avoir rendu au client à l'annulation est dépensé à nouveau.
            $creditUsed = (float) $sale->store_credit_used;
            if ($creditUsed > 0 && $sale->customer_id) {
                $customer = Customer::whereKey($sale->customer_id)->lockForUpdate()->first();
                if ($customer && $customer->creditBalance() < $creditUsed) {
                    $errors[] = "l'avoir du client a été dépensé depuis l'annulation.";
                }
            }

            // Les points rendus au client à l'annulation sont dépensés à nouveau.
            if ($loyaltyError = LoyaltyService::restoreBlocker($sale)) {
                $errors[] = $loyaltyError;
            }

            if (!empty($errors)) {
                return implode(' ', $errors);
            }

            LoyaltyService::redebitOnRestore($sale);

            if ($creditUsed > 0 && $sale->customer_id) {
                CustomerCredit::create([
                    'shop_id' => $sale->shop_id, 'customer_id' => $sale->customer_id, 'user_id' => Auth::id(),
                    'sale_id' => $sale->id, 'amount' => -$creditUsed, 'type' => 'used',
                    'notes' => "Réactivation de la vente {$sale->ticket_number}",
                ]);
            }

            foreach ($sale->items as $item) {
                if (isset($lockedProducts[$item->id])) {
                    StockMovementService::recordSaleRestore(
                        $lockedProducts[$item->id],
                        $item->quantity,
                        $sale->shop_id,
                        $sale
                    );
                }
            }

            // Une vente à crédit retrouve son statut d'impayée : la passer en
            // « completed » laissait croire qu'elle était soldée.
            $sale->update(['status' => $sale->remaining_amount > 0 ? 'pending' : 'completed']);
            LoyaltyService::sync($sale, 'Réactivation');

            return null;
        });

        if ($error) {
            return back()->with('error', "Impossible de réactiver la vente : {$error}");
        }

        return redirect()->route('sales.index', ['code_user' => $code_user])
            ->with('success', 'Vente ' . $sale->ticket_number . ' réactivée avec succès.');
    }
}
