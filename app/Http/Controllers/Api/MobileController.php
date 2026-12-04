<?php

namespace App\Http\Controllers\Api;

use App\Support\PaymentMethod;
use App\Rules\QuantityForProduct;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Preorder;
use App\Models\Product;
use App\Models\Sale;
use App\Services\ActivityLogger;
use App\Services\SaleCreationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MobileController extends Controller
{
    /**
     * Vérifie que $shopId appartient bien au compte du token authentifié.
     * Sans ce contrôle, n'importe quel token valide pourrait lire ou écrire
     * les données d'une boutique appartenant à un autre compte.
     */
    private function authorizeShop($user, $shopId): bool
    {
        return $shopId && $user->accessibleShopsQuery()->where('id', $shopId)->exists();
    }

    /**
     * Une page de synchronisation, parcourue par curseur.
     *
     * L'ancien `limit()` sans ordre ni curseur renvoyait un sous-ensemble arbitraire,
     * puis un `timestamp` à now() : tout ce qui dépassait la limite n'était jamais
     * synchronisé. Désormais :
     * - ordre stable (updated_at, id) et `next_cursor` tant que `has_more` ;
     * - `timestamp` n'avance qu'à la dernière page, et vaut l'heure d'AVANT la lecture :
     *   une ligne modifiée pendant le parcours sera relue au prochain passage. Un ancien
     *   client qui ignore le curseur relit la même page, il ne saute rien ;
     * - `>=` sur last_sync : un doublon se résout par id côté client, une perte non.
     */
    private function syncPage(Request $request, $query, int $perPage, callable $map)
    {
        $startedAt = now();
        $lastSync = $request->input('last_sync');

        if ($lastSync) {
            $query->where('updated_at', '>=', $lastSync);
        }

        $page = $query->orderBy('updated_at')->orderBy('id')
            ->cursorPaginate($perPage, ['*'], 'cursor', $request->input('cursor'));

        return response()->json([
            'status' => 'success',
            'data' => collect($page->items())->map($map)->values(),
            'has_more' => $page->hasMorePages(),
            'next_cursor' => $page->nextCursor()?->encode(),
            'timestamp' => $page->hasMorePages() ? $lastSync : $startedAt->toIso8601String(),
        ]);
    }

    public function syncSales(Request $request)
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $shopId = $request->input('shop_id');

        if (!$this->authorizeShop($user, $shopId)) {
            return response()->json(['error' => 'Unauthorized shop'], 403);
        }

        // Toute la boutique, comme products et customers : filtrer sur l'auteur du
        // token (le propriétaire) laissait de côté les ventes des caissiers.
        $query = Sale::with(['customer', 'items'])->where('shop_id', $shopId);

        return $this->syncPage($request, $query, 100, function ($sale) {
            return [
                'id' => $sale->id,
                'ticket_number' => $sale->ticket_number,
                'total' => $sale->total,
                'status' => $sale->status,
                'payment_method' => $sale->payment_method,
                'customer_name' => $sale->customer?->name,
                'date' => $sale->sale_date,
            ];
        });
    }

    public function syncProducts(Request $request)
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $shopId = $request->input('shop_id');

        if (!$this->authorizeShop($user, $shopId)) {
            return response()->json(['error' => 'Unauthorized shop'], 403);
        }

        $query = Product::where('shop_id', $shopId)
            ->where('is_active', true);

        return $this->syncPage($request, $query, 500, function ($product) {
            return [
                'id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'stock' => $product->stock_quantity,
                'price' => $product->selling_price,
                'track_stock' => $product->track_stock,
            ];
        });
    }

    public function syncCustomers(Request $request)
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $shopId = $request->input('shop_id');

        if (!$this->authorizeShop($user, $shopId)) {
            return response()->json(['error' => 'Unauthorized shop'], 403);
        }

        $query = Customer::where('shop_id', $shopId);

        return $this->syncPage($request, $query, 500, function ($customer) {
            return [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'email' => $customer->email,
            ];
        });
    }

    /**
     * Crée une vente via le même SaleCreationService que le formulaire web et l'API v1 —
     * mêmes totaux/taxes, même vérification de stock avec verrouillage, même journal de
     * mouvements de stock. Avant ce correctif, cette route créait la vente "à la main" en
     * contournant complètement ces protections (survente possible, taxes toujours à 0).
     */
    public function createSale(Request $request)
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $shopId = $request->input('shop_id');

        // Client et produits bornés à la boutique visée (même règle que StoreSaleApiRequest).
        $validated = $request->validate([
            'shop_id' => 'required|exists:shops,id',
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('shop_id', $shopId)],
            'payment_method' => ['required', PaymentMethod::saleRule()],
            'amount_paid' => 'nullable|numeric|min:0',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['required', Rule::exists('products', 'id')->where('shop_id', $shopId)],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', new QuantityForProduct],
            'items.*.unit_price' => 'required|numeric|min:0',
        ]);

        if (!$this->authorizeShop($user, $validated['shop_id'])) {
            return response()->json(['error' => 'Unauthorized shop'], 403);
        }

        // Le client mobile ne collecte pas toujours un montant payé explicite : par défaut,
        // on considère la vente réglée intégralement (comportement préexistant de cette route).
        if (!isset($validated['amount_paid'])) {
            $subtotal = 0;
            foreach ($validated['items'] as $item) {
                $subtotal += $item['unit_price'] * $item['quantity'];
            }
            $validated['amount_paid'] = $subtotal;
        }

        $shop = $user->accessibleShopsQuery()->findOrFail($validated['shop_id']);
        $validated['user_id'] = $user->id;

        try {
            $sale = SaleCreationService::create($validated, $shop);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        ActivityLogger::created($sale, $sale->ticket_number);

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $sale->id,
                'ticket_number' => $sale->ticket_number,
            ],
        ], 201);
    }

    public function getShopInfo(Request $request)
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $shopId = $request->input('shop_id');
        $shop = $user->accessibleShopsQuery()->find($shopId);

        if (!$shop) {
            return response()->json(['error' => 'Shop not found'], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $shop->id,
                'name' => $shop->name,
                'currency' => $shop->currency,
                'tax_rate' => $shop->default_tax_rate,
            ],
        ]);
    }
}
