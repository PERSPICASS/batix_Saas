<?php

namespace App\Services;

use App\Models\CreditNote;
use App\Models\Inventory;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\Purchase;
use App\Models\Quote;
use App\Models\Sale;
use App\Models\Shop;
use App\Services\Fne\FneDisplay;
use App\Support\GlobalDiscount;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\PDF as PdfWrapper;

/**
 * La génération PDF des pièces commerciales.
 *
 * Le projet n'en avait aucune — pas de bibliothèque, rien qui écrive de PDF nulle part —
 * alors que QuoteMail et InvoiceMail attachaient déjà `quotes/{id}.pdf`. L'envoi échouait
 * donc systématiquement (voir 5d669b3).
 *
 * Rien n'est stocké sur disque : le PDF est produit à la demande. Une pièce est immuable
 * une fois émise, son rendu est donc reproductible à l'identique, et un fichier stocké ne
 * serait qu'un cache à invalider — plus une copie de données fiscales à sauvegarder et à
 * purger.
 *
 * Le ticket sort au format ruban 58 ou 80 mm (réglage de la boutique), celui des
 * imprimantes de caisse. La facture et le
 * devis sortent en A4.
 */
class DocumentPdf
{
    /** Points PostScript (1 pt = 1/72") par mm : 80 mm = 226,77 pt ; 58 mm = 164,41 pt. */
    private const POINTS_PER_MM = 2.834645;

    /** En-tête, méta, totaux et pied : ce que le ticket occupe sans aucune ligne. */
    private const RECEIPT_BASE_HEIGHT = 250;

    /** Un article occupe deux lignes : son libellé, puis quantité × prix. */
    private const RECEIPT_LINE_HEIGHT = 24;

    /**
     * Rendre un document dans la langue de sa boutique.
     *
     * La locale est posée le temps du rendu puis restaurée : elle ne doit pas déborder sur
     * la suite de la requête, qui sert par ailleurs l'interface du gérant — lequel peut
     * naviguer dans une autre langue que celle de ses documents.
     */
    private function inShopLocale(?Shop $shop, callable $render): mixed
    {
        $previous = app()->getLocale();
        app()->setLocale($shop?->documentLocale() ?? 'fr');

        try {
            return $render();
        } finally {
            app()->setLocale($previous);
        }
    }

    public function forSale(Sale $sale): PdfWrapper
    {
        $width = $this->receiptWidthMm($sale);

        return $this->inShopLocale($sale->shop, fn () => Pdf::loadView('pdf.ticket', $this->ticketData($sale) + ['browser' => false])
            ->setPaper([0, 0, $width * self::POINTS_PER_MM, $this->receiptHeight($sale)]));
    }

    /**
     * Le même ticket, en page HTML que la caisse imprime sans quitter l'écran : l'aperçu
     * d'impression du navigateur prend la largeur du rouleau.
     */
    public function ticketHtml(Sale $sale): string
    {
        return $this->inShopLocale($sale->shop, fn () => view('pdf.ticket', $this->ticketData($sale) + ['browser' => true])->render());
    }

    private function ticketData(Sale $sale): array
    {
        $sale->loadMissing(['items.returns', 'items.product:id,unit', 'shop', 'customer', 'user', 'exchangedSale:id,ticket_number', 'payments']);

        return [
            'sale' => $sale,
            'logo' => $this->logo($sale->shop),
            'shop' => $sale->shop,
            'width' => $this->receiptWidthMm($sale),
            'currencySymbol' => get_currency_symbol($sale->shop?->currency),
            // Le solde n'est montré que si la fidélité est active, ou si la vente a touché
            // aux points : un client sans programme n'a rien à lire là.
            'loyaltyBalance' => $sale->customer && ($sale->shop?->loyalty_enabled || $sale->loyalty_points_earned > 0 || $sale->loyalty_points_used > 0)
                ? $sale->customer->loyaltyPoints()
                : null,
        ];
    }

    private function receiptWidthMm(Sale $sale): int
    {
        return (int) ($sale->shop?->receipt_width ?: 80) === 58 ? 58 : 80;
    }

    /**
     * Le logo de la boutique, embarqué dans le document.
     *
     * En données plutôt que par URL : dompdf devrait sinon aller chercher le fichier sur le
     * réseau depuis le serveur lui-même, ce qui est lent, dépend de la joignabilité du site
     * et échouerait derrière toute protection. Le fichier est lu sur le disque.
     *
     * Null si la boutique n'a pas de logo, ou si le fichier a disparu du stockage — un
     * document doit sortir dans tous les cas, sans logo plutôt que pas du tout.
     */
    private function logo(?Shop $shop): ?string
    {
        if (!$shop?->logo || !Storage::disk('public')->exists($shop->logo)) {
            return null;
        }

        $contents = Storage::disk('public')->get($shop->logo);
        $mime = Storage::disk('public')->mimeType($shop->logo) ?: 'image/png';

        return 'data:' . $mime . ';base64,' . base64_encode($contents);
    }

    /**
     * Hauteur du ruban, ajustée au contenu.
     *
     * dompdf ne sait pas réduire un format au contenu : une hauteur fixe généreuse
     * imprimait une longue bande blanche après chaque ticket, soit du papier perdu à
     * chaque vente. La hauteur est donc estimée, avec une marge de sécurité — mieux vaut
     * quelques millimètres de trop qu'un ticket coupé.
     */
    private function receiptHeight(Sale $sale): float
    {
        $height = self::RECEIPT_BASE_HEIGHT
            + $sale->items->count() * self::RECEIPT_LINE_HEIGHT;

        // Le bloc « Retours » : un titre et une ligne par article retourné.
        $returned = $sale->items->filter(fn ($item) => $item->returns->isNotEmpty())->count();
        if ($returned > 0) {
            $height += 16 + $returned * 12;
        }

        // Une vente à crédit ajoute le reste dû et son échéance.
        if ($sale->remaining_amount > 0) {
            $height += 30;
        }

        // Échange et avoir : une ligne chacun.
        $height += 12 * collect([$sale->exchanged_sale_id, $sale->exchange_credit > 0, $sale->store_credit_used > 0, $sale->store_credit_kept > 0, $sale->loyalty_amount > 0])->filter()->count();

        // Fidélité : points gagnés et solde.
        if ($sale->customer_id && ($sale->shop?->loyalty_enabled || $sale->loyalty_points_earned > 0)) {
            $height += 24;
        }

        // Le détail des paiements : une ligne par moyen (au plus large, sans filtrer).
        $height += 12 * $sale->payments->where('kind', 'sale')->count();

        if ($sale->status === 'cancelled') {
            $height += 25;
        }

        if ($sale->shop?->invoice_footer) {
            $height += 20;
        }

        // Le logo occupe sa place en haut : l'oublier pousserait la fin du ticket hors du
        // ruban, dont la hauteur est calculée et non ajustée après coup.
        if ($this->logo($sale->shop)) {
            $height += 40;
        }

        // Sur 58 mm, les libellés passent plus souvent à la ligne.
        return $this->receiptWidthMm($sale) === 58 ? $height * 1.3 : $height;
    }

    public function forInvoice(Invoice $invoice): PdfWrapper
    {
        $invoice->loadMissing(['items.product:id,unit', 'shop', 'customer', 'user']);

        return $this->inShopLocale($invoice->shop, fn () => Pdf::loadView('pdf.invoice', [
            'invoice' => $invoice,
            'logo' => $this->logo($invoice->shop),
            'shop' => $invoice->shop,
            'currencySymbol' => get_currency_symbol($invoice->shop?->currency),
            // Ventilation par taux : une ligne « TVA » unique ne dit pas de quoi le montant
            // est fait, et les taux varient par ligne depuis 9583217.
            // La ventilation doit se réconcilier avec le tax_amount de la facture : la
            // remise du document réduit la base, donc chaque tranche aussi.
            'taxBreakdown' => $this->taxBreakdown($invoice->items, 'total', (float) $invoice->discount_amount),
            'fne' => FneDisplay::for($invoice),
        ])->setPaper('a4'));
    }

    public function forCreditNote(CreditNote $creditNote): PdfWrapper
    {
        $creditNote->loadMissing(['items.invoiceItem.product:id,unit', 'shop', 'customer', 'invoice']);

        return $this->inShopLocale($creditNote->shop, fn () => Pdf::loadView('pdf.credit-note', [
            'creditNote' => $creditNote,
            'logo' => $this->logo($creditNote->shop),
            'shop' => $creditNote->shop,
            'currencySymbol' => get_currency_symbol($creditNote->shop?->currency),
            'fne' => FneDisplay::for($creditNote),
            'fneTitle' => __('documents.fne_credit_title'),
        ])->setPaper('a4'));
    }

    /** Le bon de commande envoyé au fournisseur. */
    public function forPurchase(Purchase $purchase): PdfWrapper
    {
        $purchase->loadMissing(['items.product:id,unit', 'shop', 'supplier']);

        return $this->inShopLocale($purchase->shop, fn () => Pdf::loadView('pdf.purchase-order', [
            'purchase' => $purchase,
            'logo' => $this->logo($purchase->shop),
            'shop' => $purchase->shop,
            'currencySymbol' => get_currency_symbol($purchase->currency ?: $purchase->shop?->currency),
        ])->setPaper('a4'));
    }

    /** Le résultat d'un inventaire : attendu, compté, écart et sa valeur, par produit. */
    public function forInventory(Inventory $inventory): PdfWrapper
    {
        $inventory->loadMissing(['items.product:id,name,sku,unit', 'shop', 'user']);

        return $this->inShopLocale($inventory->shop, fn () => Pdf::loadView('pdf.inventory', [
            'inventory' => $inventory,
            // Par nom : c'est ainsi qu'on relit un inventaire, rayon par rayon.
            'items' => $inventory->items->sortBy(fn (InventoryItem $item) => mb_strtolower($item->product?->name ?? ''))->values(),
            'logo' => $this->logo($inventory->shop),
            'shop' => $inventory->shop,
            'currencySymbol' => get_currency_symbol($inventory->shop?->currency),
        ])->setPaper('a4'));
    }

    /** Le détail d'une boutique de « Mes boutiques » (ShopReport), pour la période choisie. */
    public function forShopReport(Shop $shop, array $report, array $period): PdfWrapper
    {
        return $this->inShopLocale($shop, fn () => Pdf::loadView('pdf.shop-report', [
            'shop' => $shop,
            'report' => $report,
            'period' => $period,
            'logo' => $this->logo($shop),
            'currencySymbol' => get_currency_symbol($shop->currency),
        ])->setPaper('a4'));
    }

    public function forQuote(Quote $quote): PdfWrapper
    {
        $quote->loadMissing(['items.product:id,name,unit', 'shop', 'customer', 'user']);

        return $this->inShopLocale($quote->shop, fn () => Pdf::loadView('pdf.quote', [
            'quote' => $quote,
            'logo' => $this->logo($quote->shop),
            'shop' => $quote->shop,
            'currencySymbol' => get_currency_symbol($quote->shop?->currency),
            'taxBreakdown' => $this->taxBreakdown($quote->items, 'line_total'),
        ])->setPaper('a4'));
    }

    /**
     * Base imposable et taxe, regroupées par taux.
     *
     * @return array<int, array{rate: float, base: float, tax: float}>
     */
    private function taxBreakdown($items, string $totalColumn = 'total', float $documentDiscount = 0): array
    {
        $bands = [];

        foreach ($items as $item) {
            $rate = (float) ($item->tax_rate ?? 0);

            // Les lignes de facture stockent un total TTC (voir InvoiceItem::saving), les
            // lignes de devis un line_total HT : on ramène les deux à une base HT.
            $lineTotal = (float) $item->{$totalColumn};
            $base = $totalColumn === 'total'
                ? $lineTotal - (float) $item->tax_amount
                : $lineTotal;

            $key = (string) $rate;
            $bands[$key] ??= ['rate' => $rate, 'base' => 0.0, 'tax' => 0.0];
            $bands[$key]['base'] += $base;
            $bands[$key]['tax'] += $base * $rate / 100;
        }

        // Du taux le plus élevé au plus bas : l'exonéré se lit en dernier.
        usort($bands, fn ($a, $b) => $b['rate'] <=> $a['rate']);

        // La remise du document est répartie au prorata : chaque tranche voit sa base
        // réduite dans la même proportion, sans quoi la somme des tranches ne
        // correspondrait plus à la TVA de la pièce.
        $ratio = GlobalDiscount::ratio(
            array_sum(array_column($bands, 'base')),
            $documentDiscount
        );

        return array_map(
            fn ($band) => [
                'rate' => $band['rate'],
                'base' => round($band['base'] * $ratio, 2),
                'tax' => round($band['tax'] * $ratio, 2),
            ],
            $bands
        );
    }
}
