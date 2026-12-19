<?php

namespace App\Support;

use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Sale;
use Illuminate\Support\Collection;

/**
 * Ce qu'un client a acheté et ce qu'il doit, calculés à la lecture.
 *
 * Total achats (arrêté avec Fred le 2026-12-19) = ventes au comptoir et factures émises,
 * moins retours et avoirs : la définition du CA. La colonne `customers.total_purchases` ne
 * retenait que les factures payées, donc ni la caisse ni les dettes ; plus rien ne la lit.
 */
final class CustomerFigures
{
    /**
     * Pose `total_purchases` et `amount_due` sur chaque client, en requêtes groupées.
     *
     * @param  iterable<Customer>  $customers
     */
    public static function attach(iterable $customers): void
    {
        $customers = Collection::make($customers);
        if ($customers->isEmpty()) {
            return;
        }

        $ids = $customers->pluck('id')->all();
        // `total` a déjà baissé des retours (SaleReturnService).
        $sales = Sale::whereIn('customer_id', $ids)->where('status', '!=', 'cancelled')
            ->groupBy('customer_id')->selectRaw('customer_id, SUM(total) AS amount')->pluck('amount', 'customer_id');
        $invoices = Invoice::whereIn('customer_id', $ids)->whereIn('status', ['sent', 'paid'])
            ->groupBy('customer_id')->selectRaw('customer_id, SUM(total) AS amount')->pluck('amount', 'customer_id');
        $credited = CreditNote::query()
            ->join('invoices', 'invoices.id', '=', 'credit_notes.invoice_id')
            ->whereNull('invoices.deleted_at')
            ->whereIn('invoices.customer_id', $ids)->whereIn('invoices.status', ['sent', 'paid'])
            ->groupBy('invoices.customer_id')
            ->selectRaw('invoices.customer_id AS customer_id, SUM(credit_notes.total) AS amount')->pluck('amount', 'customer_id');
        $due = Receivables::byCustomer($customers->pluck('shop_id')->unique()->all(), $ids);

        foreach ($customers as $customer) {
            $id = $customer->id;
            $customer->setAttribute('total_purchases', round((float) ($sales[$id] ?? 0) + (float) ($invoices[$id] ?? 0) - (float) ($credited[$id] ?? 0), 2));
            $customer->setAttribute('amount_due', $due[$id] ?? 0.0);
            // Des chiffres calculés, pas des colonnes à enregistrer.
            $customer->syncOriginalAttributes(['total_purchases', 'amount_due']);
        }
    }
}
