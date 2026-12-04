<?php

namespace App\Support;

/**
 * Les moyens de paiement d'une vente au comptoir.
 *
 * La liste était recopiée dans chaque validation (vente, échange, créances, API, mobile,
 * synchronisation hors ligne) : en ajouter un en oubliait toujours un. Elle vit ici, et la
 * contrainte CHECK de `sales.payment_method` / `sale_payments.method` en est le miroir.
 */
final class PaymentMethod
{
    /** Ce qu'un client remet réellement : chaque ligne de `sale_payments`. */
    public const MONEY = [
        'cash', 'orange_money', 'mtn_momo', 'moov_money', 'wave',
        'card', 'transfer', 'check',
        // Ancien « mobile money » générique, avant les opérateurs distincts : encore lu
        // sur les anciennes ventes et accepté des files hors ligne d'avant la mise à jour.
        'mobile',
    ];

    /**
     * Ce que porte `sales.payment_method` : un moyen unique, « multiple » quand la vente
     * en combine plusieurs, « credit » quand il reste un dû.
     */
    public const SALE = [...self::MONEY, 'multiple', 'credit'];

    /** Les opérateurs mobile money : leurs paiements portent une référence de transaction. */
    public const MOBILE_MONEY = ['orange_money', 'mtn_momo', 'moov_money', 'wave', 'mobile'];

    /** Le seul moyen qui rend la monnaie : on ne rend pas un surplus par Wave. */
    public const CASH = 'cash';

    public static function moneyRule(): string
    {
        return 'in:' . implode(',', self::MONEY);
    }

    public static function saleRule(): string
    {
        return 'in:' . implode(',', self::SALE);
    }

    /**
     * Le moyen résumé d'une vente à partir de ses paiements.
     *
     * @param  array<int, array{method: string, amount: float|int|string}>  $payments
     */
    public static function summarize(array $payments, float $remaining): string
    {
        if ($remaining > 0) {
            return 'credit';
        }

        $methods = array_values(array_unique(array_map(
            fn ($p) => $p['method'],
            array_filter($payments, fn ($p) => (float) $p['amount'] > 0),
        )));

        return match (count($methods)) {
            0 => self::CASH,
            1 => $methods[0],
            default => 'multiple',
        };
    }
}
