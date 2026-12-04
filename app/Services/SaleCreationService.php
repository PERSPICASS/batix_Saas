<?php

namespace App\Services;

use App\Support\Unit;
use App\Models\Customer;
use App\Models\CustomerCredit;
use App\Models\Product;
use App\Models\Sale;
use App\Models\RegisterSession;
use Illuminate\Support\Carbon;
use App\Support\PaymentMethod;
use App\Support\GlobalDiscount;
use App\Models\Shop;
use App\Support\ConcurrencySafe;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleCreationService
{
    /**
     * Create a sale and its items from already-validated data, computing totals,
     * change/remaining/credit status, and (via SaleItem's model events) the
     * resulting stock movements.
     *
     * Shared by the web sale form (SaleController::store) and the public API
     * (Api\V1\SaleController::store) so both stay in lockstep — the pricing math
     * only lives in one place.
     *
     * $data must already be validated and contain: user_id, customer_id?,
     * payment_method, amount_paid, discount_amount?, credit_due_date?, notes?,
     * items[{product_id, quantity, unit_price}].
     *
     * payments[{method, amount}] — ce que le client remet, moyen par moyen (la caisse).
     * Fourni, il décide de `amount_paid` et de `payment_method` ; absent (API, mobile,
     * ventes hors ligne d'avant la mise à jour), une ligne unique est déduite des deux.
     */
    public static function create(array $data, Shop $shop): Sale
    {
        // ticket_number is generated from the last known number (see Sale::generateTicketNumber);
        // two concurrent sales can compute the same candidate number. Retrying regenerates a
        // fresh one on each attempt instead of losing the sale to a raw constraint violation.
        return ConcurrencySafe::retryOnDuplicate(fn () => DB::transaction(function () use ($data, $shop) {
            $items = $data['items'];
            unset($data['items']);

            // Aggregate quantities per product (an item list can reference the same
            // product more than once) and lock the rows for the duration of the
            // transaction, to prevent two concurrent sales from oversell the same stock.
            $neededByProduct = [];
            foreach ($items as $itemData) {
                $neededByProduct[$itemData['product_id']] = Unit::round(($neededByProduct[$itemData['product_id']] ?? 0) + $itemData['quantity']);
            }

            // The shop boundary lives here, not in each caller's validation: the web
            // form, the offline sync and the API all land in this method, and an
            // `exists:products,id` rule accepts any tenant's product. Without it, a sale
            // decremented another account's stock and copied its product onto the ticket.
            $products = Product::whereIn('id', array_keys($neededByProduct))
                ->where('shop_id', $shop->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if (!empty($data['customer_id']) && !$shop->customers()->whereKey($data['customer_id'])->exists()) {
                throw ValidationException::withMessages(['customer_id' => "Ce client n'appartient pas à cette boutique."]);
            }

            $errors = [];
            foreach ($neededByProduct as $productId => $neededQty) {
                $product = $products->get($productId);

                if (!$product) {
                    $errors['items'][] = "Le produit #{$productId} n'appartient pas à cette boutique.";
                } elseif ($product->track_stock && $product->stock_quantity < $neededQty) {
                    $errors['items'][] = "Stock insuffisant pour « {$product->name} » (disponible : {$product->stock_quantity}, demandé : {$neededQty}).";
                }
            }

            if (!empty($errors)) {
                throw ValidationException::withMessages($errors);
            }

            $subtotal = 0;
            $taxAmount = 0;
            $productItems = [];

            foreach ($items as $itemData) {
                $product = $products->get($itemData['product_id']);
                $lineTotal = $itemData['unit_price'] * $itemData['quantity'];
                $lineTax = $lineTotal * ($product->tax_rate ?? 0) / 100;
                $subtotal += $lineTotal;
                $taxAmount += $lineTax;
                $productItems[] = array_merge($itemData, ['product' => $product]);
            }

            // Une remise sur la vente entière réduit la base imposable. Elle était
            // retranchée du TTC, donc après la taxe, ce qui surévaluait la TVA dès qu'un
            // geste commercial était fait au comptoir.
            $discount = GlobalDiscount::effective($subtotal, $data['discount_amount'] ?? 0);
            $taxAmount = round($taxAmount * GlobalDiscount::ratio($subtotal, $discount), 2);
            $total = round($subtotal - $discount + $taxAmount, 2);

            // Ce qui paie la vente sans être de l'argent remis aujourd'hui : l'avoir d'un
            // échange et l'avoir du client. Ils comptent dans `amount_paid` (la vente est
            // réglée), et sont gardés à part pour le ticket et la caisse.
            $exchangeCredit = round((float) ($data['exchange_credit'] ?? 0), 2);
            $storeCreditUsed = round((float) ($data['store_credit_used'] ?? 0), 2);
            $customer = self::creditCustomer($data, $shop, $storeCreditUsed, (float) ($data['store_credit_kept'] ?? 0));

            if ($storeCreditUsed > 0) {
                $available = $customer->creditBalance();
                if ($storeCreditUsed > $available) {
                    throw ValidationException::withMessages(['store_credit_used' => "L'avoir de ce client n'est que de " . number_format($available, 0, ',', ' ') . '.']);
                }
                if ($storeCreditUsed > $total) {
                    throw ValidationException::withMessages(['store_credit_used' => "L'avoir utilisé dépasse le total de la vente."]);
                }
            }

            // Les points de fidélité paient comme un avoir : ils comptent dans
            // `amount_paid`, sans être de l'argent remis aujourd'hui.
            $loyaltyPoints = (int) ($data['loyalty_points_used'] ?? 0);
            $loyaltyCustomer = $loyaltyPoints > 0 && !empty($data['customer_id'])
                ? Customer::whereKey($data['customer_id'])->lockForUpdate()->first()
                : null;
            $loyaltyAmount = LoyaltyService::redeemAmount($shop, $loyaltyCustomer, $loyaltyPoints, $total - $exchangeCredit - $storeCreditUsed);

            $detailed = isset($data['payments']);
            $payments = self::payments($data);
            unset($data['payments']);
            $tendered = round(array_sum(array_column($payments, 'amount')), 2);

            if ($detailed) {
                // On ne rend pas la monnaie par Wave ni par carte : ce qui n'est pas des
                // espèces ne peut dépasser ce qu'il reste à payer une fois les avoirs déduits.
                $nonCash = round(array_sum(array_map(
                    fn ($p) => $p['method'] === PaymentMethod::CASH ? 0 : $p['amount'],
                    $payments,
                )), 2);
                $due = max(0, round($total - $exchangeCredit - $storeCreditUsed - $loyaltyAmount, 2));
                if ($nonCash > $due) {
                    throw ValidationException::withMessages(['payments' => 'Seules les espèces rendent la monnaie : les autres moyens ne peuvent dépasser ' . number_format($due, 0, ',', ' ') . '.']);
                }
                $data['amount_paid'] = $tendered;
            }

            $amountPaid = round((float) $data['amount_paid'] + $exchangeCredit + $storeCreditUsed + $loyaltyAmount, 2);
            $remaining = max(0, $total - $amountPaid);
            $change = max(0, $amountPaid - $total);

            // Le surplus d'un échange peut être gardé en avoir plutôt que rendu : jamais plus
            // que ce surplus, et seulement au client nommé (un client de passage n'a pas de
            // compte où le retrouver).
            $kept = round((float) ($data['store_credit_kept'] ?? 0), 2);
            if ($kept > 0 && $kept > round($change, 2)) {
                throw ValidationException::withMessages(['store_credit_kept' => "On ne peut garder en avoir que ce qui reste à rendre (" . number_format($change, 0, ',', ' ') . ').']);
            }
            $change = round($change - $kept, 2);

            $data['amount_paid'] = $amountPaid;
            $data['exchange_credit'] = $exchangeCredit;
            $data['store_credit_used'] = $storeCreditUsed;
            $data['store_credit_kept'] = $kept;
            $data['loyalty_points_used'] = $loyaltyPoints;
            $data['loyalty_amount'] = $loyaltyAmount;
            $data['loyalty_points_earned'] = 0;

            if ($detailed) {
                $data['payment_method'] = PaymentMethod::summarize($payments, $remaining);
            }

            $data['status'] = $remaining > 0 ? 'pending' : 'completed';
            $data['subtotal'] = $subtotal;
            $data['tax_amount'] = $taxAmount;
            $data['discount_amount'] = $discount;
            $data['total'] = $total;
            $data['change_amount'] = $change;
            $data['remaining_amount'] = $remaining;

            if ($remaining <= 0) {
                $data['credit_due_date'] = null;
            }

            // La session du vendeur qui couvrait la vente : maintenant au comptoir, à
            // l'heure réelle pour une vente hors ligne synchronisée plus tard.
            if (!array_key_exists('register_session_id', $data)) {
                $at = !empty($data['sale_date']) ? Carbon::parse($data['sale_date']) : null;
                $data['register_session_id'] = RegisterSession::coveringFor($data['user_id'] ?? null, $shop->id, $at)?->id;
            }

            $sale = $shop->sales()->create($data);

            foreach ($productItems as $itemData) {
                $product = $itemData['product'];

                $parentName = null;
                if ($product->parent_id) {
                    $parent = $product->parent ?? Product::find($product->parent_id);
                    $parentName = $parent?->name;
                }

                $sale->items()->create([
                    'product_id' => $product->id,
                    'product_name' => $parentName ? "{$parentName} › {$product->name}" : $product->name,
                    'sku' => $product->sku,
                    'quantity' => $itemData['quantity'],
                    'unit_price' => $itemData['unit_price'],
                    'tax_rate' => $product->tax_rate ?? 0,
                    'discount_amount' => 0,
                    // Le prix catalogue du moment, seulement quand le prix facturé en
                    // diffère : c'est ce qui montre la remise consentie sur la ligne.
                    'list_price' => abs((float) $product->selling_price - (float) $itemData['unit_price']) >= 0.005 ? $product->selling_price : null,
                ]);
            }

            self::recordPayments($sale, $payments, $change, $data['user_id'] ?? null);

            if ($storeCreditUsed > 0) {
                CustomerCredit::create([
                    'shop_id' => $shop->id, 'customer_id' => $customer->id, 'user_id' => $data['user_id'] ?? null,
                    'sale_id' => $sale->id, 'amount' => -$storeCreditUsed, 'type' => 'used',
                    'notes' => "Utilisé sur la vente {$sale->ticket_number}",
                ]);
            }

            if ($kept > 0) {
                CustomerCredit::create([
                    'shop_id' => $shop->id, 'customer_id' => $customer->id, 'user_id' => $data['user_id'] ?? null,
                    'sale_id' => $sale->id, 'amount' => $kept, 'type' => 'exchange_kept',
                    'notes' => "Reste de l'échange, vente {$sale->ticket_number}",
                ]);
            }

            LoyaltyService::recordRedeem($sale, $data['user_id'] ?? null);
            LoyaltyService::sync($sale);

            return $sale;
        }));
    }

    /**
     * Les encaissements de la vente : les espèces en une ligne, chaque autre paiement à
     * part (deux paiements Wave ont chacun leur référence de transaction).
     *
     * @return array<int, array{method: string, amount: float, reference?: string|null}>
     */
    private static function payments(array $data): array
    {
        if (isset($data['payments'])) {
            $lines = $data['payments'];
        } else {
            // Ancien format : un moyen et un montant. « multiple » et l'acompte d'un crédit
            // ne disent pas comment l'argent a été remis.
            $method = in_array($data['payment_method'] ?? null, PaymentMethod::MONEY, true)
                ? $data['payment_method']
                : 'unspecified';
            $lines = [['method' => $method, 'amount' => $data['amount_paid'] ?? 0]];
        }

        $cash = 0.0;
        $others = [];
        foreach ($lines as $line) {
            $amount = round((float) $line['amount'], 2);
            if ($amount <= 0) {
                continue;
            }
            if ($line['method'] === PaymentMethod::CASH) {
                $cash = round($cash + $amount, 2);
            } else {
                $others[] = ['method' => $line['method'], 'amount' => $amount, 'reference' => $line['reference'] ?? null];
            }
        }

        return $cash > 0 ? [['method' => PaymentMethod::CASH, 'amount' => $cash], ...$others] : $others;
    }

    /**
     * Une ligne par moyen, pour ce qui reste en caisse : la monnaie rendue sort des espèces.
     * Quand elle dépasse les espèces remises (échange contre moins cher), la ligne espèces
     * est négative : ces billets sont sortis du tiroir, la clôture doit le savoir.
     */
    private static function recordPayments(Sale $sale, array $payments, float $change, ?int $userId): void
    {
        // Une ligne par paiement hors espèces : deux paiements Wave ont chacun leur
        // référence de transaction. Les espèces, elles, se fondent en une ligne nette de
        // la monnaie rendue.
        $lines = [];
        $cash = 0.0;
        foreach ($payments as $payment) {
            if ($payment['method'] === PaymentMethod::CASH) {
                $cash += $payment['amount'];
            } else {
                $reference = mb_strtoupper(trim((string) ($payment['reference'] ?? '')));
                $lines[] = [
                    'method' => $payment['method'],
                    'amount' => (float) $payment['amount'],
                    'reference' => $reference !== '' && in_array($payment['method'], PaymentMethod::MOBILE_MONEY, true) ? $reference : null,
                ];
            }
        }

        // Ancien format à moyen unique non espèces payé en trop (API, file hors ligne
        // d'avant) : la monnaie se retire de ce moyen, comme avant.
        if ($cash == 0 && count($lines) === 1 && $change > 0) {
            $lines[0]['amount'] = round($lines[0]['amount'] - $change, 2);
            $change = 0;
        }

        $cashNet = round($cash - $change, 2);
        if ($cashNet != 0) {
            array_unshift($lines, ['method' => PaymentMethod::CASH, 'amount' => $cashNet, 'reference' => null]);
        }

        foreach ($lines as $line) {
            if ($line['amount'] == 0 || ($line['amount'] < 0 && $line['method'] !== PaymentMethod::CASH)) {
                continue;
            }

            $sale->payments()->create([
                'shop_id' => $sale->shop_id,
                'user_id' => $userId,
                'method' => $line['method'],
                'amount' => $line['amount'],
                'reference' => $line['reference'],
                'kind' => 'sale',
                'register_session_id' => $sale->register_session_id,
            ]);
        }
    }

    /**
     * Le client dont l'avoir est utilisé ou alimenté, verrouillé : deux ventes simultanées
     * ne doivent pas dépenser deux fois le même avoir.
     */
    private static function creditCustomer(array $data, Shop $shop, float $used, float $kept): ?Customer
    {
        if ($used <= 0 && $kept <= 0) {
            return null;
        }

        $customer = empty($data['customer_id'])
            ? null
            : $shop->customers()->whereKey($data['customer_id'])->lockForUpdate()->first();

        if (!$customer) {
            throw ValidationException::withMessages([
                ($used > 0 ? 'store_credit_used' : 'store_credit_kept') => "Choisissez un client enregistré : un avoir s'attache à un client.",
            ]);
        }

        return $customer;
    }
}
