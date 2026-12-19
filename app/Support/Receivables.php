<?php

namespace App\Support;

use App\Models\Invoice;
use App\Models\Sale;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ce que les clients doivent aujourd'hui : le reste dû des ventes à crédit, plus les
 * factures envoyées non payées, avoirs déduits.
 *
 * Source unique pour « Mes boutiques », la page Créances, le résumé quotidien et la fiche
 * client : la page Créances ignorait les factures et annonçait « tout est soldé » pendant
 * que « Mes boutiques » affichait la dette.
 */
final class Receivables
{
    /** Le reste dû d'une facture : jamais stocké, ses avoirs viennent s'y opposer. */
    public const INVOICE_OWED = '(invoices.total - (SELECT COALESCE(SUM(credit_notes.total), 0) FROM credit_notes WHERE credit_notes.invoice_id = invoices.id))';

    /** Les ventes qui ont un reste à payer. */
    public static function sales(array $shopIds): Builder
    {
        return Sale::query()
            ->whereIn('sales.shop_id', $shopIds)
            ->whereIn('sales.status', ['pending', 'completed'])
            ->where('sales.remaining_amount', '>', 0);
    }

    /** Les factures envoyées dont il reste quelque chose à payer. */
    public static function invoices(array $shopIds): Builder
    {
        return Invoice::query()
            ->whereIn('invoices.shop_id', $shopIds)
            ->where('invoices.status', 'sent')
            ->whereRaw(self::INVOICE_OWED.' > 0');
    }

    public static function invoicesOwed(Builder $invoices): float
    {
        return round((float) $invoices->selectRaw('SUM('.self::INVOICE_OWED.') AS owed')->value('owed'), 2);
    }

    /** @return array<int, float>  indexé par boutique */
    public static function byShop(array $shopIds): array
    {
        return self::grouped($shopIds, 'shop_id');
    }

    /** @return array<int, float>  indexé par client */
    public static function byCustomer(array $shopIds, array $customerIds): array
    {
        return self::grouped($shopIds, 'customer_id', $customerIds);
    }

    private static function grouped(array $shopIds, string $column, ?array $only = null): array
    {
        $owed = [];
        $sales = self::sales($shopIds)
            ->when($only !== null, fn ($q) => $q->whereIn("sales.{$column}", $only))
            ->groupBy("sales.{$column}")
            ->selectRaw("sales.{$column} AS owner_id, SUM(sales.remaining_amount) AS owed");
        $invoices = self::invoices($shopIds)
            ->when($only !== null, fn ($q) => $q->whereIn("invoices.{$column}", $only))
            ->groupBy("invoices.{$column}")
            ->selectRaw("invoices.{$column} AS owner_id, SUM(".self::INVOICE_OWED.') AS owed');

        foreach ([$sales, $invoices] as $query) {
            foreach ($query->toBase()->get() as $row) {
                $owed[$row->owner_id] = round(($owed[$row->owner_id] ?? 0) + (float) $row->owed, 2);
            }
        }

        return $owed;
    }
}
