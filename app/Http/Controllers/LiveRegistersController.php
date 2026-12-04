<?php

namespace App\Http\Controllers;

use App\Models\RegisterSession;
use App\Models\SaleItem;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Le suivi des caisses en direct : pour le gérant et l'administrateur, chaque caisse
 * ouverte de ses boutiques (qui, depuis quand, combien, ce que le tiroir doit contenir)
 * et ce qui mérite un coup d'œil. La page se recharge seule.
 */
class LiveRegistersController extends Controller
{
    /** Au-delà, la remise d'une session est signalée quand la boutique n'a pas de plafond. */
    private const DEFAULT_DISCOUNT_ALERT = 15.0;

    public function __invoke(): Response
    {
        $user = Auth::user();
        abort_unless($user->isAccountAdmin() || $user->role === 'manager', 403);

        $shopIds = $user->accessibleShopsQuery()->pluck('shops.id');

        $open = RegisterSession::whereIn('shop_id', $shopIds)
            ->whereNull('closed_at')
            ->with(['register:id,name', 'shop:id,name,currency,max_cashier_discount'])
            ->orderBy('opened_at')
            ->get()
            ->map(fn (RegisterSession $s) => $this->row($s));

        $closedToday = RegisterSession::whereIn('shop_id', $shopIds)
            ->whereNotNull('closed_at')
            ->where('closed_at', '>=', now()->startOfDay())
            ->with(['register:id,name', 'shop:id,name,currency'])
            ->latest('closed_at')
            ->get()
            ->map(fn (RegisterSession $s) => [
                'id' => $s->id,
                'shop' => $s->shop?->name,
                'currency' => $s->shop?->currency,
                'register' => $s->register?->name,
                'opened_by_name' => $s->opened_by_name,
                'closed_at' => $s->closed_at?->toIso8601String(),
                'expected_cash' => (float) $s->expected_cash,
                'counted_cash' => (float) $s->counted_cash,
                'difference' => round((float) $s->counted_cash - (float) $s->expected_cash, 2),
            ]);

        return Inertia::render('CashRegisters/Live', [
            'open' => $open,
            'closedToday' => $closedToday,
            'refreshedAt' => now()->toIso8601String(),
        ]);
    }

    private function row(RegisterSession $s): array
    {
        $sales = $s->sales()->where('status', '!=', 'cancelled');
        $revenue = round((float) (clone $sales)->sum('total'), 2);
        $globalDiscount = (float) (clone $sales)->sum('discount_amount');
        $lineDiscount = (float) SaleItem::whereIn('sale_id', (clone $sales)->select('id'))
            ->whereNotNull('list_price')
            ->whereColumn('list_price', '>', 'unit_price')
            ->selectRaw('COALESCE(SUM((list_price - unit_price) * quantity), 0) AS d')
            ->value('d');
        $discount = round($globalDiscount + $lineDiscount, 2);
        $discountRate = $revenue + $discount > 0 ? round($discount / ($revenue + $discount) * 100, 1) : 0.0;
        $threshold = $s->shop?->max_cashier_discount !== null ? (float) $s->shop->max_cashier_discount : self::DEFAULT_DISCOUNT_ALERT;

        $momo = $s->mobileMoneyCheck();
        $approvals = (clone $sales)->whereNotNull('discount_approved_by')->count()
            + $s->returns()->whereNotNull('approved_by')->count()
            + $s->movements()->whereNotNull('approved_by')->count();

        return [
            'id' => $s->id,
            'shop' => $s->shop?->name,
            'currency' => $s->shop?->currency,
            'register' => $s->register?->name,
            'opened_by_name' => $s->opened_by_name,
            'opened_at' => $s->opened_at?->toIso8601String(),
            'sales_count' => (clone $sales)->count(),
            'last_sale_at' => ($last = (clone $sales)->max('created_at')) ? \Illuminate\Support\Carbon::parse($last)->toIso8601String() : null,
            'revenue' => $revenue,
            'totals_by_method' => $s->totalsByMethod(),
            'expected_cash' => $s->expectedCash(),
            'cash_out' => $s->cashOut(),
            'cash_refunds' => $s->cashRefunds(),
            'discount' => $discount,
            'discount_rate' => $discountRate,
            'momo_missing' => $momo['missing'],
            'momo_duplicates' => $momo['duplicates'],
            'approvals' => $approvals,
            'alerts' => array_values(array_filter([
                $momo['missing'] > 0 ? 'momo_missing' : null,
                $momo['duplicates'] > 0 ? 'momo_duplicate' : null,
                $discountRate > $threshold ? 'big_discount' : null,
                $approvals > 0 ? 'approvals' : null,
            ])),
        ];
    }
}
