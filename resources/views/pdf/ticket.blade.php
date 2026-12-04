{{--
    Ticket de caisse, sur rouleau de 58 ou 80 mm (réglage de la boutique).

    Sert deux fois : le PDF (dompdf, envoyé par WhatsApp) et, avec $browser, la page que
    la caisse imprime directement depuis le navigateur.

    Pas de mise en page en colonnes flottantes : dompdf les rend mal sur un support étroit.
    Tout passe par des tableaux, seule construction qu'il compose de façon fiable.
--}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <style>
        @if (!empty($browser))
            @page { size: {{ $width }}mm auto; margin: 2mm; }
            html, body { width: {{ $width - 4 }}mm; }
        @else
            @page { margin: 6pt; }
        @endif
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: {{ ($width ?? 80) < 70 ? '7pt' : '8pt' }};
            color: #000;
            margin: 0;
        }
        .center { text-align: center; }
        .right { text-align: right; }
        .bold { font-weight: bold; }
        .shop-name { font-size: 11pt; font-weight: bold; }
        .muted { color: #444; font-size: 7pt; }
        .rule { border-top: 1px dashed #000; margin: 5pt 0; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; padding: 1pt 0; }
        .totals td { padding: 1pt 0; }
        .grand td { font-size: 10pt; font-weight: bold; padding-top: 3pt; }
        .cancelled {
            border: 1pt solid #000;
            padding: 3pt;
            text-align: center;
            font-weight: bold;
            margin-bottom: 4pt;
        }
    </style>
</head>
<body>

@if ($sale->status === 'cancelled')
    {{-- Un ticket annulé peut avoir été imprimé avant de l'être : le dire explicitement
         évite qu'il circule comme une pièce valide. --}}
    <div class="cancelled">{{ __('documents.sale_cancelled') }}</div>
@endif

<div class="center">
    @if ($logo)
        <img src="{{ $logo }}" alt="" style="max-height: 32pt; max-width: 120pt; margin-bottom: 3pt;">
    @endif
    <div class="shop-name">{{ $shop?->name }}</div>
    @if ($shop?->address)
        <div class="muted">{{ $shop->address }}@if ($shop->city), {{ $shop->city }}@endif</div>
    @endif
    @if ($shop?->phone)
        <div class="muted">{{ __('documents.phone') }} {{ $shop->phone }}</div>
    @endif
    @if ($shop?->tax_id)
        <div class="muted">{{ __('documents.tax_id') }} : {{ $shop->tax_id }}</div>
    @endif
</div>

<div class="rule"></div>

<table>
    <tr>
        <td>{{ __('documents.receipt') }}</td>
        <td class="right bold">{{ $sale->ticket_number }}</td>
    </tr>
    <tr>
        <td>{{ __('documents.date') }}</td>
        <td class="right">{{ $sale->sale_date?->format('d/m/Y H:i') }}</td>
    </tr>
    @if ($sale->customer)
        <tr>
            <td>{{ __('documents.customer') }}</td>
            <td class="right">{{ $sale->customer->name }}</td>
        </tr>
    @endif
    @if ($sale->user)
        <tr>
            <td>{{ __('documents.seller') }}</td>
            <td class="right">{{ $sale->user->name }}</td>
        </tr>
    @endif
</table>

<div class="rule"></div>

{{-- Ce que le client garde : les lignes s'additionnent au sous-total (qui est celui d'après
     les retours). Les retours sont listés à part, plutôt que mêlés à chaque ligne. --}}
<table>
    @foreach ($sale->items as $item)
        @php($kept = \App\Support\Unit::round($item->quantity - $item->returns->sum('quantity_returned')))
        @if ($kept > 0)
            <tr>
                <td colspan="2">{{ $item->product_name }}</td>
            </tr>
            <tr>
                <td class="muted">
                    {{ \App\Support\Unit::format($kept, $item->product?->unit) }} × {{ number_format($item->unit_price, 2, ',', ' ') }}
                </td>
                <td class="right">{{ number_format($item->unit_price * $kept, 2, ',', ' ') }}</td>
            </tr>
            @if ($item->list_price !== null && (float) $item->list_price > (float) $item->unit_price)
                {{-- Remise par ligne : le prix facturé est déjà net, on montre le geste. --}}
                <tr>
                    <td class="muted">&nbsp;&nbsp;{{ __('documents.line_discount', ['price' => number_format($item->list_price, 2, ',', ' ')]) }}</td>
                    <td class="right muted">-{{ number_format(((float) $item->list_price - (float) $item->unit_price) * $kept, 2, ',', ' ') }}</td>
                </tr>
            @endif
        @endif
    @endforeach
</table>

@if ($sale->items->contains(fn ($item) => $item->returns->isNotEmpty()))
    <div class="muted" style="margin-top: 4pt; font-weight: bold;">{{ __('documents.returns') }}</div>
    <table>
        @foreach ($sale->items->filter(fn ($item) => $item->returns->isNotEmpty()) as $item)
            <tr>
                <td class="muted">{{ $item->product_name }} × {{ \App\Support\Unit::format($item->returns->sum('quantity_returned'), $item->product?->unit) }}</td>
                <td class="right">-{{ number_format($item->returns->sum('refund_amount'), 2, ',', ' ') }}</td>
            </tr>
        @endforeach
    </table>
@endif

<div class="rule"></div>

<table class="totals">
    <tr>
        <td>{{ __('documents.subtotal') }}</td>
        <td class="right">{{ number_format($sale->subtotal, 2, ',', ' ') }} {{ $currencySymbol }}</td>
    </tr>
    @if ($sale->tax_amount > 0)
        <tr>
            <td>{{ __('documents.tax') }}</td>
            <td class="right">{{ number_format($sale->tax_amount, 2, ',', ' ') }} {{ $currencySymbol }}</td>
        </tr>
    @endif
    @if ($sale->discount_amount > 0)
        <tr>
            <td>{{ __('documents.discount') }}</td>
            <td class="right">-{{ number_format($sale->discount_amount, 2, ',', ' ') }} {{ $currencySymbol }}</td>
        </tr>
    @endif
    <tr class="grand">
        <td>{{ __('documents.total') }}</td>
        <td class="right">{{ number_format($sale->total, 2, ',', ' ') }} {{ $currencySymbol }}</td>
    </tr>
</table>

<div class="rule"></div>

<table>
    @if ($sale->exchangedSale)
        <tr>
            <td colspan="2">{{ __('documents.exchange_of', ['number' => $sale->exchangedSale->ticket_number]) }}</td>
        </tr>
    @endif
    {{-- Comment la vente a été réglée. `amount_paid` additionne l'argent remis et les avoirs :
         l'afficher tel quel, puis l'avoir en négatif, laissait croire qu'on retirait l'avoir
         de ce que le client avait payé. --}}
    @php($cashPaid = max(0, (float) $sale->amount_paid - (float) $sale->exchange_credit - (float) $sale->store_credit_used - (float) $sale->loyalty_amount))
    @if ($sale->exchange_credit > 0)
        <tr>
            <td>{{ __('documents.exchange_credit') }}</td>
            <td class="right">{{ number_format($sale->exchange_credit, 2, ',', ' ') }} {{ $currencySymbol }}</td>
        </tr>
    @endif
    @if ($sale->store_credit_used > 0)
        <tr>
            <td>{{ __('documents.store_credit_used') }}</td>
            <td class="right">{{ number_format($sale->store_credit_used, 2, ',', ' ') }} {{ $currencySymbol }}</td>
        </tr>
    @endif
    @if ($sale->loyalty_amount > 0)
        <tr>
            <td>{{ __('documents.loyalty_used', ['points' => number_format($sale->loyalty_points_used, 0, ',', ' ')]) }}</td>
            <td class="right">{{ number_format($sale->loyalty_amount, 2, ',', ' ') }} {{ $currencySymbol }}</td>
        </tr>
    @endif
    <tr>
        <td>{{ __('documents.amount_paid') }}</td>
        <td class="right">{{ number_format($cashPaid, 2, ',', ' ') }} {{ $currencySymbol }}</td>
    </tr>
    {{-- Le détail par moyen dès qu'il dit quelque chose de plus que « Payé » : plusieurs
         moyens, ou un opérateur mobile money. Les espèces y figurent telles que remises
         (la ligne enregistrée est nette de la monnaie rendue). --}}
    @php($lines = $sale->payments->where('kind', 'sale')->where('method', '!=', 'unspecified')->values())
    @if ($lines->count() > 1 || ($lines->count() === 1 && $lines[0]->method !== 'cash'))
        @foreach ($lines as $line)
            @php($shown = (float) $line->amount + ($line->method === 'cash' ? (float) $sale->change_amount : 0))
            <tr>
                <td class="muted">&nbsp;&nbsp;{{ __('documents.payment_methods.' . $line->method) }}@if ($line->reference) · {{ $line->reference }}@endif</td>
                <td class="right muted">{{ number_format($shown, 2, ',', ' ') }} {{ $currencySymbol }}</td>
            </tr>
        @endforeach
    @endif
    @if ($sale->store_credit_kept > 0)
        <tr>
            <td class="bold">{{ __('documents.store_credit_kept') }}</td>
            <td class="right bold">{{ number_format($sale->store_credit_kept, 2, ',', ' ') }} {{ $currencySymbol }}</td>
        </tr>
    @endif
    @if ($sale->change_amount > 0)
        <tr>
            <td>{{ __('documents.change') }}</td>
            <td class="right">{{ number_format($sale->change_amount, 2, ',', ' ') }} {{ $currencySymbol }}</td>
        </tr>
    @endif
    @if ($sale->remaining_amount > 0)
        {{-- Vente à crédit : le reste dû doit figurer sur le ticket que le client emporte. --}}
        <tr>
            <td class="bold">{{ __('documents.balance_due') }}</td>
            <td class="right bold">{{ number_format($sale->remaining_amount, 2, ',', ' ') }} {{ $currencySymbol }}</td>
        </tr>
        @if ($sale->credit_due_date)
            <tr>
                <td>{{ __('documents.due_date') }}</td>
                <td class="right">{{ $sale->credit_due_date->format('d/m/Y') }}</td>
            </tr>
        @endif
    @endif
    {{-- Les points de fidélité : ce que la vente a rapporté, et le solde du client. --}}
    @if (($loyaltyBalance ?? null) !== null)
        @if ($sale->loyalty_points_earned > 0)
            <tr>
                <td>{{ __('documents.loyalty_earned') }}</td>
                <td class="right">+{{ number_format($sale->loyalty_points_earned, 0, ',', ' ') }}</td>
            </tr>
        @endif
        <tr>
            <td>{{ __('documents.loyalty_balance') }}</td>
            <td class="right">{{ number_format($loyaltyBalance, 0, ',', ' ') }} pts</td>
        </tr>
    @endif
</table>

<div class="rule"></div>

<div class="center muted">
    @if ($shop?->invoice_footer)
        <div>{{ $shop->invoice_footer }}</div>
    @endif
    <div>{{ __('documents.thanks') }}</div>
</div>

</body>
</html>
