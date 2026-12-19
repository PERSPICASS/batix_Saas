/**
 * Un montant tel qu'on l'écrit partout : « 24 350 FCFA », décimales seulement s'il y en a.
 * Le pendant serveur est format_currency() (app/Helpers/ShopHelper.php).
 */
const SYMBOLS: Record<string, string> = { XOF: 'FCFA', XAF: 'FCFA', EUR: '€', USD: '$', GBP: '£', MAD: 'DH', TND: 'DT' };

export const currencySymbol = (currency: string): string => SYMBOLS[currency] ?? currency;

export function formatAmount(amount: number | string | null | undefined): string {
    // Les colonnes décimales arrivent de Laravel en texte (« 5950.00 ») malgré leur type TS.
    const number = Number(amount ?? 0);
    const value = Number.isFinite(number) ? Math.round(number * 100) / 100 : 0;
    const decimals = Number.isInteger(value) ? 0 : 2;

    // `+ 0` : un arrondi à -0 s'écrirait « -0 ».
    return new Intl.NumberFormat('fr-FR', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(value + 0);
}

export function formatMoney(amount: number | string | null | undefined, currency: string): string {
    return `${formatAmount(amount)} ${currencySymbol(currency)}`;
}
