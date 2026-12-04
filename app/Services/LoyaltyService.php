<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\LoyaltyMovement;
use App\Models\Sale;
use App\Models\Shop;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * La fidélité : un client nommé gagne des points sur ce qu'il a réellement payé, et les
 * dépense comme un avoir.
 *
 * Le solde est la somme des mouvements (comme l'avoir client) : rien n'est stocké sur le
 * client, donc rien ne peut diverger. Les points gagnés d'une vente sont *resynchronisés*
 * (retour, annulation, réactivation, crédit soldé) plutôt que recalculés à la main à
 * chaque endroit : on calcule ce que la vente devrait avoir rapporté, et on écrit l'écart.
 */
class LoyaltyService
{
    /** La valeur, en monnaie, de ces points dans cette boutique. */
    public static function valueOf(Shop $shop, int $points): float
    {
        return round($points * (float) $shop->loyalty_point_value, 2);
    }

    /**
     * L'argent réellement payé sur la vente : ni le crédit restant dû, ni ce qui a été
     * payé par un avoir (échange, avoir client) — il a déjà rapporté des points sur la
     * vente d'origine —, ni par des points.
     */
    public static function paidBase(Sale $sale): float
    {
        $credits = (float) $sale->exchange_credit + (float) $sale->store_credit_used + (float) $sale->loyalty_amount;

        return max(0, round(min((float) $sale->total, (float) $sale->amount_paid) - $credits, 2));
    }

    /** Les points que la vente doit avoir rapportés, dans son état actuel. */
    public static function earnedFor(Sale $sale, Shop $shop): int
    {
        if ($sale->status === 'cancelled' || !$sale->customer_id || (float) $shop->loyalty_earn_per <= 0) {
            return 0;
        }

        return (int) floor(self::paidBase($sale) / (float) $shop->loyalty_earn_per + 1e-9);
    }

    /**
     * Valide et chiffre l'usage de points sur une nouvelle vente.
     *
     * @return float le montant que les points paient
     */
    public static function redeemAmount(Shop $shop, ?Customer $customer, int $points, float $due): float
    {
        if ($points <= 0) {
            return 0.0;
        }
        if (!$shop->loyalty_enabled) {
            throw ValidationException::withMessages(['loyalty_points_used' => "La fidélité n'est pas activée dans cette boutique."]);
        }
        if (!$customer) {
            throw ValidationException::withMessages(['loyalty_points_used' => 'Choisissez un client enregistré : les points appartiennent à un client.']);
        }
        if ($points < (int) $shop->loyalty_min_redeem) {
            throw ValidationException::withMessages(['loyalty_points_used' => "Les points s'utilisent à partir de {$shop->loyalty_min_redeem}."]);
        }

        $balance = $customer->loyaltyPoints();
        if ($points > $balance) {
            throw ValidationException::withMessages(['loyalty_points_used' => "Ce client n'a que {$balance} points."]);
        }

        $amount = self::valueOf($shop, $points);
        if ($amount > round($due, 2) + 0.005) {
            throw ValidationException::withMessages(['loyalty_points_used' => 'Les points utilisés dépassent ce qui reste à payer (' . number_format($due, 0, ',', ' ') . ').']);
        }

        return $amount;
    }

    /** Débite les points utilisés sur une vente qui vient d'être créée. */
    public static function recordRedeem(Sale $sale, ?int $userId): void
    {
        if ((int) $sale->loyalty_points_used <= 0 || !$sale->customer_id) {
            return;
        }

        LoyaltyMovement::create([
            'shop_id' => $sale->shop_id, 'customer_id' => $sale->customer_id, 'sale_id' => $sale->id, 'user_id' => $userId,
            'points' => -(int) $sale->loyalty_points_used, 'type' => 'redeem',
            'notes' => "Utilisés sur la vente {$sale->ticket_number}",
        ]);
    }

    /** Annulation : les points dépensés reviennent au client. */
    public static function refundRedeem(Sale $sale): void
    {
        if ((int) $sale->loyalty_points_used <= 0 || !$sale->customer_id) {
            return;
        }

        LoyaltyMovement::create([
            'shop_id' => $sale->shop_id, 'customer_id' => $sale->customer_id, 'sale_id' => $sale->id, 'user_id' => Auth::id(),
            'points' => (int) $sale->loyalty_points_used, 'type' => 'redeem',
            'notes' => "Annulation de la vente {$sale->ticket_number}",
        ]);
    }

    /**
     * Réactivation : le motif de refus si le client a dépensé entre-temps les points que
     * l'annulation lui avait rendus. Verrouille le client jusqu'à la fin de la transaction.
     */
    public static function restoreBlocker(Sale $sale): ?string
    {
        $points = (int) $sale->loyalty_points_used;
        if ($points <= 0 || !$sale->customer_id) {
            return null;
        }

        $customer = Customer::whereKey($sale->customer_id)->lockForUpdate()->first();

        return $customer && $customer->loyaltyPoints() < $points
            ? "les points de fidélité du client ont été dépensés depuis l'annulation."
            : null;
    }

    /** Réactivation : les points rendus à l'annulation sont dépensés à nouveau. */
    public static function redebitOnRestore(Sale $sale): void
    {
        $points = (int) $sale->loyalty_points_used;
        if ($points <= 0 || !$sale->customer_id) {
            return;
        }

        LoyaltyMovement::create([
            'shop_id' => $sale->shop_id, 'customer_id' => $sale->customer_id, 'sale_id' => $sale->id, 'user_id' => Auth::id(),
            'points' => -$points, 'type' => 'redeem',
            'notes' => "Réactivation de la vente {$sale->ticket_number}",
        ]);
    }

    /**
     * Aligne les points gagnés de la vente sur son état actuel, en écrivant l'écart.
     *
     * Une boutique qui a désactivé la fidélité ne fait plus gagner de points, mais un
     * retour retire encore ceux qu'une vente avait rapportés.
     */
    public static function sync(Sale $sale, ?string $why = null): void
    {
        if (!$sale->customer_id) {
            return;
        }

        $shop = $sale->relationLoaded('shop') ? $sale->shop : Shop::find($sale->shop_id);
        if (!$shop) {
            return;
        }

        $current = (int) LoyaltyMovement::where('sale_id', $sale->id)->where('type', 'earn')->sum('points');
        $target = self::earnedFor($sale, $shop);

        if (!$shop->loyalty_enabled) {
            // Plus rien à gagner, mais on peut encore perdre ce qui a été gagné.
            $target = min($target, $current);
        }

        if ($target !== $current) {
            LoyaltyMovement::create([
                'shop_id' => $sale->shop_id, 'customer_id' => $sale->customer_id, 'sale_id' => $sale->id, 'user_id' => Auth::id(),
                'points' => $target - $current, 'type' => 'earn',
                'notes' => ($why ?? ($target > $current ? 'Gagnés' : 'Retirés')) . " — vente {$sale->ticket_number}",
            ]);
        }

        if ((int) $sale->loyalty_points_earned !== $target) {
            $sale->forceFill(['loyalty_points_earned' => $target])->saveQuietly();
        }
    }
}
