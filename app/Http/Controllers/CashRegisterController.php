<?php

namespace App\Http\Controllers;

use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\Expense;
use App\Models\HeldSale;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\ManagerApproval;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Les sessions de caisse : ouvrir (fond de caisse), sortir de l'argent, clôturer
 * (comptage), et les tickets mis en attente.
 *
 * Frontière de compte : les modèles liés par la route passent par BelongsToShop
 * (boutiques accessibles) ; ce qui arrive en champ de formulaire (une caisse, un client)
 * est revérifié ici contre la boutique active.
 */
class CashRegisterController extends Controller
{
    private function activeShop(): Shop
    {
        $shop = Auth::user()->accessibleShopsQuery()->find(get_active_shop_id());
        abort_unless($shop, 403, 'Veuillez sélectionner une boutique active.');

        return $shop;
    }

    private function money(float|int|string|null $amount): string
    {
        return number_format((float) $amount, 0, ',', ' ');
    }

    public function open(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'cash_register_id' => 'required|integer',
            'opening_float' => 'required|numeric|min:0|max:9999999999',
        ]);

        $user = Auth::user();
        $shop = $this->activeShop();
        $register = $shop->cashRegisters()->where('is_active', true)->find($validated['cash_register_id']);

        if (!$register) {
            throw ValidationException::withMessages(['cash_register_id' => 'Cette caisse n\'existe pas dans cette boutique.']);
        }

        if ($mine = RegisterSession::openFor($user)) {
            throw ValidationException::withMessages(['cash_register_id' => "Vous avez déjà une session ouverte ({$mine->register?->name}). Clôturez-la d'abord."]);
        }

        if ($register->openSession()->exists()) {
            throw ValidationException::withMessages(['cash_register_id' => "{$register->name} est déjà ouverte par quelqu'un d'autre."]);
        }

        try {
            $session = $register->sessions()->create([
                'shop_id' => $shop->id,
                'opened_by' => $user->id,
                'opened_by_name' => $user->name,
                'opened_at' => now(),
                'opening_float' => $validated['opening_float'],
            ]);
        } catch (QueryException) {
            // L'index partiel « une session ouverte par caisse » : quelqu'un l'a ouverte
            // entre l'affichage et le clic.
            throw ValidationException::withMessages(['cash_register_id' => "{$register->name} vient d'être ouverte par quelqu'un d'autre."]);
        }

        ActivityLogger::message('create', 'register_opened', [
            'register' => $register->name, 'amount' => $this->money($session->opening_float),
        ], $session);

        return back()->with('success', "{$register->name} ouverte.");
    }

    public function cashOut(Request $request, string $code_user, RegisterSession $session): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => 'required|numeric|gt:0|max:9999999999',
            'reason' => 'required|string|max:255',
            'as_expense' => 'boolean',
            'approval_token' => 'nullable|string|max:100',
        ]);

        $user = Auth::user();
        $this->ensureOperable($session, $user);
        // L'argent qui sort du tiroir sans vente : validé par le gérant pour un caissier.
        $approverId = ManagerApproval::require($user, $validated['approval_token'] ?? null, $session->shop_id, 'cash_out');

        DB::transaction(function () use ($session, $validated, $user, $approverId) {
            $session = RegisterSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            // On ne sort pas du tiroir plus que ce qu'il contient.
            $available = $session->expectedCash();
            if ((float) $validated['amount'] > $available) {
                throw ValidationException::withMessages(['amount' => 'Le tiroir ne contient que ' . $this->money($available) . ' en espèces.']);
            }

            $expenseId = null;
            if ($validated['as_expense'] ?? false) {
                $expenseId = Expense::create([
                    'shop_id' => $session->shop_id,
                    'user_id' => $user->id,
                    'title' => $validated['reason'],
                    'amount' => $validated['amount'],
                    'category' => 'other',
                    'expense_date' => now()->toDateString(),
                    'payment_method' => 'cash',
                    'notes' => "Sortie de caisse ({$session->register?->name})",
                ])->id;
            }

            CashMovement::create([
                'shop_id' => $session->shop_id,
                'register_session_id' => $session->id,
                'user_id' => $user->id,
                'type' => 'out',
                'amount' => $validated['amount'],
                'reason' => $validated['reason'],
                'expense_id' => $expenseId,
                'approved_by' => $approverId,
            ]);
        });

        return back()->with('success', 'Sortie de caisse enregistrée : ' . $this->money($validated['amount']) . '.');
    }

    public function close(Request $request, string $code_user, RegisterSession $session): RedirectResponse
    {
        $validated = $request->validate([
            'counted_cash' => 'required_without:counted_breakdown|numeric|min:0|max:9999999999',
            'closing_notes' => 'nullable|string|max:500',
            'approval_token' => 'nullable|string|max:100',
            // Le billetage : nombre de billets et de pièces par coupure. Quand il est
            // fourni, c'est lui qui fait foi : le total compté en est la somme.
            'counted_breakdown' => 'nullable|array|max:30',
            'counted_breakdown.*' => 'integer|min:0|max:100000',
        ]);

        $breakdown = null;
        if (!empty($validated['counted_breakdown'])) {
            $breakdown = [];
            foreach ($validated['counted_breakdown'] as $denomination => $count) {
                if (!is_numeric($denomination) || (float) $denomination <= 0) {
                    throw ValidationException::withMessages(['counted_breakdown' => 'Coupure invalide.']);
                }
                if ((int) $count > 0) {
                    $breakdown[(string) (float) $denomination] = (int) $count;
                }
            }
            krsort($breakdown, SORT_NUMERIC);
            $validated['counted_cash'] = round(array_sum(array_map(
                fn ($d, $n) => (float) $d * $n, array_keys($breakdown), $breakdown
            )), 2);
        }

        $user = Auth::user();
        $this->ensureOperable($session, $user);

        $session = DB::transaction(function () use ($session, $validated, $user, $breakdown) {
            $session = RegisterSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            if (!$session->isOpen()) {
                throw ValidationException::withMessages(['counted_cash' => 'Cette session est déjà clôturée.']);
            }

            $expected = $session->expectedCash();
            $difference = round(abs((float) $validated['counted_cash'] - (float) $expected), 2);
            if ($difference >= 0.01 && blank($validated['closing_notes'] ?? null)) {
                throw ValidationException::withMessages(['closing_notes' => "Le compte ne tombe pas juste : indiquez le motif de l'écart."]);
            }

            // Un écart important se constate à deux : le gérant le valide par son code PIN.
            $approverId = $difference > $session->closingApprovalAbove()
                ? ManagerApproval::require($user, $validated['approval_token'] ?? null, $session->shop_id, 'close_difference')
                : null;

            $session->update([
                'expected_cash' => $expected,
                'counted_cash' => $validated['counted_cash'],
                'counted_breakdown' => $breakdown ?: null,
                'closing_notes' => $validated['closing_notes'] ?? null,
                'closing_approved_by_name' => $approverId ? User::find($approverId)?->name : null,
                'closed_by' => $user->id,
                'closed_by_name' => $user->name,
                'closed_at' => now(),
            ]);

            return $session;
        });

        ActivityLogger::message('update', 'register_closed', [
            'register' => $session->register?->name,
            'amount' => $this->money($session->counted_cash),
        ], $session, [
            'expected' => (float) $session->expected_cash,
            'counted' => (float) $session->counted_cash,
        ]);

        return redirect()->route('cash-registers.sessions.show', ['session' => $session->id])
            ->with('success', 'Caisse clôturée.');
    }

    /** Le rapport de clôture (ou l'état en cours d'une session ouverte). */
    public function show(string $code_user, RegisterSession $session): Response
    {
        // Un caissier ne voit que ses propres sessions ; le gérant voit toute la boutique.
        abort_unless($this->canManage() || $session->opened_by === Auth::id(), 403);

        $session->load(['register:id,name', 'shop:id,currency']);

        $sales = $session->sales()
            ->with('payments:id,sale_id,method,amount')
            ->orderBy('created_at')
            ->get(['id', 'ticket_number', 'total', 'status', 'payment_method', 'remaining_amount', 'created_at', 'register_session_id']);

        return Inertia::render('CashRegisters/Show', [
            'session' => $this->summary($session),
            'sales' => $sales,
            'movements' => $session->movements()->with('user:id,name')->latest()->get(['id', 'amount', 'type', 'reason', 'expense_id', 'user_id', 'created_at']),
        ]);
    }

    /** L'historique des sessions de la boutique active, et ses caisses. */
    public function index(): Response
    {
        $shop = $this->activeShop();

        $sessions = RegisterSession::where('shop_id', $shop->id)
            ->when(!$this->canManage(), fn ($q) => $q->where('opened_by', Auth::id()))
            ->with(['register:id,name', 'shop:id,currency'])
            ->latest('opened_at')
            ->paginate(30)
            ->through(fn (RegisterSession $s) => $this->summary($s, withTotals: false));

        return Inertia::render('CashRegisters/Index', [
            'sessions' => $sessions,
            'registers' => $shop->cashRegisters()->orderBy('name')->get(['id', 'name', 'is_active']),
            'canManage' => $this->canManage(),
        ]);
    }

    /**
     * Le rapport Z : la journée de la boutique, toutes caisses et sessions confondues.
     *
     * Une session appartient au jour de son ouverture (celle qui passe minuit reste sur
     * le jour où elle a commencé). Les ventes du jour sans session (API, appli mobile,
     * hors ligne sans caisse ouverte) sont montrées à part : elles ne sont dans aucun
     * tiroir, mais le chiffre de la journée doit les compter.
     */
    public function zReport(Request $request): Response
    {
        abort_unless($this->canManage(), 403);
        $shop = $this->activeShop();

        $validated = $request->validate(['date' => 'nullable|date_format:Y-m-d']);
        $day = isset($validated['date']) ? \Carbon\Carbon::createFromFormat('Y-m-d', $validated['date'])->startOfDay() : now()->startOfDay();

        $sessions = RegisterSession::where('shop_id', $shop->id)
            ->whereBetween('opened_at', [$day, $day->copy()->endOfDay()])
            ->with(['register:id,name', 'shop:id,currency'])
            ->orderBy('opened_at')
            ->get();

        $rows = $sessions->map(function (RegisterSession $s) {
            return $this->summary($s) + [
                'revenue' => round((float) $s->sales()->where('status', '!=', 'cancelled')->sum('total'), 2),
            ];
        });

        $byMethod = [];
        foreach ($rows as $row) {
            foreach ($row['totals_by_method'] as $method => $amount) {
                $byMethod[$method] = round(($byMethod[$method] ?? 0) + $amount, 2);
            }
        }

        $closed = $rows->whereNotNull('closed_at');
        $outside = Sale::where('shop_id', $shop->id)
            ->whereNull('register_session_id')
            ->where('status', '!=', 'cancelled')
            ->whereBetween('sale_date', [$day, $day->copy()->endOfDay()]);

        return Inertia::render('CashRegisters/ZReport', [
            'date' => $day->toDateString(),
            'shop' => ['id' => $shop->id, 'name' => $shop->name],
            'sessions' => $rows->values(),
            'totals' => [
                'sales_count' => $rows->sum('sales_count'),
                'revenue' => round($rows->sum('revenue'), 2),
                'by_method' => $byMethod,
                'opening_float' => round($rows->sum('opening_float'), 2),
                'cash_out' => round($rows->sum('cash_out'), 2),
                'cash_refunds' => round($rows->sum('cash_refunds'), 2),
                'expected_cash' => round($closed->sum('expected_cash'), 2),
                'counted_cash' => round($closed->sum('counted_cash'), 2),
                'difference' => round($closed->sum('counted_cash') - $closed->sum('expected_cash'), 2),
                'open_sessions' => $rows->whereNull('closed_at')->count(),
            ],
            'outside' => [
                'count' => (clone $outside)->count(),
                'revenue' => round((float) (clone $outside)->sum('total'), 2),
            ],
        ]);
    }

    public function storeRegister(Request $request): RedirectResponse
    {
        abort_unless($this->canManage(), 403);
        $shop = $this->activeShop();

        $validated = $request->validate(['name' => 'required|string|max:60']);
        if ($shop->cashRegisters()->where('name', $validated['name'])->exists()) {
            throw ValidationException::withMessages(['name' => 'Une caisse porte déjà ce nom.']);
        }

        $shop->cashRegisters()->create($validated);

        return back()->with('success', "Caisse « {$validated['name']} » créée.");
    }

    public function updateRegister(Request $request, string $code_user, CashRegister $register): RedirectResponse
    {
        abort_unless($this->canManage(), 403);

        $validated = $request->validate([
            'name' => 'required|string|max:60',
            'is_active' => 'boolean',
        ]);

        if (CashRegister::where('shop_id', $register->shop_id)->where('name', $validated['name'])->whereKeyNot($register->id)->exists()) {
            throw ValidationException::withMessages(['name' => 'Une caisse porte déjà ce nom.']);
        }

        // Désactiver une caisse ouverte laisserait une session impossible à clôturer
        // depuis la caisse.
        if (($validated['is_active'] ?? true) === false && $register->openSession()->exists()) {
            throw ValidationException::withMessages(['is_active' => 'Clôturez la session en cours avant de désactiver cette caisse.']);
        }

        $register->update($validated);

        return back()->with('success', 'Caisse mise à jour.');
    }

    // --- Ventes en attente -------------------------------------------------------

    public function hold(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'cash_register_id' => 'nullable|integer',
            'customer_id' => 'nullable|integer',
            'total' => 'required|numeric|min:0',
            'cart' => 'required|array',
            'cart.items' => 'required|array|min:1|max:200',
            'cart.items.*.product_id' => 'required|integer',
            'cart.items.*.product_name' => 'required|string|max:255',
            'cart.items.*.quantity' => 'required|numeric|gt:0',
            'cart.items.*.unit_price' => 'required|numeric|min:0',
            'cart.discount_input' => 'nullable|string|max:20',
            'cart.discount_mode' => 'nullable|in:amount,percent',
        ]);

        $shop = $this->activeShop();
        $registerId = $shop->cashRegisters()->whereKey($validated['cash_register_id'] ?? 0)->value('id');
        $customerId = $shop->customers()->whereKey($validated['customer_id'] ?? 0)->value('id');
        $items = $validated['cart']['items'];

        HeldSale::create([
            'shop_id' => $shop->id,
            'cash_register_id' => $registerId,
            'user_id' => Auth::id(),
            'customer_id' => $customerId,
            'label' => mb_strimwidth(collect($items)->pluck('product_name')->join(', '), 0, 250, '…'),
            'total' => $validated['total'],
            'cart' => $validated['cart'],
        ]);

        return back()->with('success', 'Vente mise en attente.');
    }

    /** Reprise (le ticket est rechargé par la caisse) ou abandon : la mise en attente disparaît. */
    public function release(string $code_user, HeldSale $held): RedirectResponse
    {
        $held->delete();

        return back();
    }

    // -----------------------------------------------------------------------------

    /**
     * Seul celui qui a ouvert la session, un administrateur du compte ou un gérant peut
     * y sortir de l'argent ou la clôturer.
     */
    private function ensureOperable(RegisterSession $session, $user): void
    {
        if (!$session->isOpen()) {
            throw ValidationException::withMessages(['session' => 'Cette session est déjà clôturée.']);
        }

        if ($session->opened_by !== $user->id && !$user->isAccountAdmin() && $user->role !== 'manager') {
            abort(403, "Seul celui qui a ouvert la caisse, ou un gérant, peut l'utiliser.");
        }
    }

    private function canManage(): bool
    {
        $user = Auth::user();

        return $user->isAccountAdmin() || $user->role === 'manager';
    }

    /** Ce que la caisse et le rapport affichent d'une session. */
    public function summary(RegisterSession $session, bool $withTotals = true): array
    {
        $base = [
            'id' => $session->id,
            'shop_id' => $session->shop_id,
            'register' => $session->register ? ['id' => $session->register->id, 'name' => $session->register->name] : null,
            'opened_by_name' => $session->opened_by_name,
            'opened_by' => $session->opened_by,
            'opened_at' => $session->opened_at?->toIso8601String(),
            'opening_float' => (float) $session->opening_float,
            'closed_at' => $session->closed_at?->toIso8601String(),
            'closed_by_name' => $session->closed_by_name,
            'expected_cash' => $session->expected_cash !== null ? (float) $session->expected_cash : null,
            'counted_cash' => $session->counted_cash !== null ? (float) $session->counted_cash : null,
            'closing_notes' => $session->closing_notes,
            'closing_approved_by_name' => $session->closing_approved_by_name,
            'counted_breakdown' => $session->counted_breakdown,
            'display_code' => $session->isOpen() ? $session->display_code : null,
        ];

        if (!$withTotals) {
            return $base;
        }

        return $base + [
            'totals_by_method' => $session->totalsByMethod(),
            'cash_out' => $session->cashOut(),
            'cash_refunds' => $session->cashRefunds(),
            'expected_now' => $session->expectedCash(),
            'closing_approval_above' => $session->closingApprovalAbove(),
            'sales_count' => $session->sales()->where('status', '!=', 'cancelled')->count(),
            'mobile_money' => $session->mobileMoneyCheck(),
        ];
    }
}
