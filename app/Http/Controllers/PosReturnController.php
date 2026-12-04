<?php

namespace App\Http\Controllers;

use App\Models\RegisterSession;
use App\Models\Sale;
use App\Rules\QuantityForProduct;
use App\Services\ActivityLogger;
use App\Services\ManagerApproval;
use App\Services\SaleReturnService;
use App\Support\Unit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Le retour depuis la caisse : on retrouve le ticket (scanné ou tapé), on choisit les
 * articles rendus, et l'on rembourse en espèces (du tiroir de la session) ou en avoir.
 * L'échange, lui, reprend le chemin existant : la caisse s'ouvre avec les articles
 * rendus (SaleController::create, paramètre `exchange`).
 */
class PosReturnController extends Controller
{
    /** Le ticket de la boutique active, avec ce qui peut encore en être rendu. */
    public function lookup(Request $request): JsonResponse
    {
        $validated = $request->validate(['ticket' => 'required|string|max:60']);
        $shopId = (int) get_active_shop_id();
        abort_unless(Auth::user()->accessibleShopsQuery()->whereKey($shopId)->exists(), 403);

        $sale = Sale::where('shop_id', $shopId)
            ->whereRaw('UPPER(ticket_number) = ?', [mb_strtoupper(trim($validated['ticket']))])
            ->with(['items.returns', 'customer:id,name'])
            ->first();

        if (!$sale) {
            return response()->json(['message' => "Aucun ticket « {$validated['ticket']} » dans cette boutique."], 404);
        }

        return response()->json([
            'sale' => [
                'id' => $sale->id,
                'ticket_number' => $sale->ticket_number,
                'sale_date' => $sale->sale_date?->toIso8601String(),
                'status' => $sale->status,
                'total' => (float) $sale->total,
                'customer' => $sale->customer ? ['id' => $sale->customer->id, 'name' => $sale->customer->name] : null,
                'items' => $sale->items->map(fn ($item) => [
                    'id' => $item->id,
                    'product_name' => $item->product_name,
                    'quantity' => (float) $item->quantity,
                    'unit_price' => (float) $item->unit_price,
                    'returnable' => Unit::round($item->quantity - $item->returns->sum('quantity_returned')),
                ])->values(),
            ],
        ]);
    }

    public function store(Request $request, string $code_user, Sale $sale): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user->accessibleShopsQuery()->whereKey($sale->shop_id)->exists(), 403);

        $validated = $request->validate([
            'refund_method' => 'required|in:cash,store_credit',
            'lines' => 'required|array|min:1|max:100',
            'lines.*.sale_item_id' => 'required|integer',
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', new QuantityForProduct],
            'lines.*.reason' => 'required|in:defective,wrong_item,not_satisfied,other',
            'notes' => 'nullable|string|max:500',
            'approval_token' => 'nullable|string|max:100',
        ]);

        if ($sale->status === 'cancelled') {
            throw ValidationException::withMessages(['lines' => 'Cette vente est annulée : rien à rembourser.']);
        }
        if ($validated['refund_method'] === 'store_credit' && !$sale->customer_id) {
            throw ValidationException::withMessages(['refund_method' => "Cette vente n'a pas de client : l'avoir ne pourrait être retrouvé. Remboursez en espèces, ou faites un échange."]);
        }
        // Les espèces sortent d'un tiroir : celui d'une session ouverte dans la boutique
        // de la vente, pour que la clôture les retrouve.
        if ($validated['refund_method'] === 'cash' && !RegisterSession::coveringFor($user->id, $sale->shop_id)) {
            throw ValidationException::withMessages(['register_session' => "Ouvrez la caisse avant de rembourser en espèces."]);
        }

        $items = $sale->items()->whereIn('id', array_column($validated['lines'], 'sale_item_id'))->get()->keyBy('id');
        if ($items->count() !== count(array_unique(array_column($validated['lines'], 'sale_item_id')))) {
            throw ValidationException::withMessages(['lines' => "Un article n'appartient pas à cette vente."]);
        }

        // Un caissier ne rembourse pas seul : le gérant valide avec son code.
        $approverId = ManagerApproval::require($user, $validated['approval_token'] ?? null, $sale->shop_id, 'return');

        [$credited, $cash] = DB::transaction(function () use ($sale, $items, $validated, $user, $approverId) {
            $sale = Sale::whereKey($sale->id)->lockForUpdate()->firstOrFail();
            $credited = 0.0;
            $cash = 0.0;

            foreach ($validated['lines'] as $line) {
                [$return, , $owedBack] = SaleReturnService::record(
                    $sale, $items[$line['sale_item_id']], (float) $line['quantity'], $validated['refund_method'],
                    $line['reason'], $validated['notes'] ?? null, $user
                );

                if ($approverId) {
                    $return->update(['approved_by' => $approverId]);
                }

                if ($validated['refund_method'] === 'store_credit') {
                    SaleReturnService::keepAsStoreCredit($sale, $return, $owedBack, $user);
                }

                ActivityLogger::message('create', 'return_created', [
                    'product' => $return->saleItem?->product_name ?? $items[$line['sale_item_id']]->product_name,
                    'qty' => $line['quantity'],
                ], $return);

                $credited += max(0, $owedBack);
                $cash += (float) $return->refund_cash;
                $sale->refresh();
            }

            return [round($credited, 2), round($cash, 2)];
        });

        $message = $validated['refund_method'] === 'cash'
            ? ($cash > 0
                ? 'Retour enregistré. À rendre en espèces : ' . number_format($cash, 0, ',', ' ')
                : 'Retour enregistré. Rien à rendre en espèces : la vente était à crédit, la dette a baissé.')
            : ($credited > 0
                ? 'Retour enregistré. Avoir ajouté au client : ' . number_format($credited, 0, ',', ' ')
                : 'Retour enregistré. Rien à créditer : la vente était à crédit, la dette a baissé.');

        return back()->with('success', $message);
    }
}
