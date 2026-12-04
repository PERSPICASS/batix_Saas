/**
 * Les calculs de la fenêtre d'encaissement.
 *
 * Miroir de SaleCreationService : seules les espèces rendent la monnaie, l'avoir client
 * paie sans être de l'argent remis, et un reste dû fait une vente à crédit.
 */

export const STORE_CREDIT = 'store_credit';

export interface PaymentLine {
    method: string;
    amount: number;
    /** Référence de transaction mobile money (facultative). */
    reference?: string;
}

export interface Settlement {
    /** Tout ce qui est remis, avoir compris (« Reçu »). */
    received: number;
    /** Ce qui manque encore (« Reste ») : non nul, c'est une vente à crédit. */
    remaining: number;
    /** La monnaie à rendre, toujours en espèces. */
    change: number;
    /** Le surplus payé par un moyen qui ne rend pas la monnaie : la vente est refusée. */
    nonCashOverflow: number;
    /** L'avoir client utilisé (part de « Reçu »). */
    storeCredit: number;
    /** L'argent remis, sans l'avoir : ce que le serveur reçoit en `payments`. */
    money: PaymentLine[];
}

const cents = (n: number) => Math.round(n * 100) / 100;

/**
 * @param due ce qu'il reste à payer une fois l'avoir d'un échange déduit ; négatif quand
 *            la boutique doit rendre (échange contre moins cher).
 */
export function settle(due: number, lines: PaymentLine[]): Settlement {
    const valid = lines.filter((l) => l.amount > 0);
    const received = cents(valid.reduce((s, l) => s + l.amount, 0));
    const cash = cents(valid.filter((l) => l.method === 'cash').reduce((s, l) => s + l.amount, 0));
    const storeCredit = cents(valid.filter((l) => l.method === STORE_CREDIT).reduce((s, l) => s + l.amount, 0));

    const nonCashOverflow = cents(Math.max(0, received - cash - Math.max(0, due)));

    return {
        received,
        remaining: cents(Math.max(0, due - received)),
        change: cents(Math.max(0, received - due)),
        nonCashOverflow,
        storeCredit,
        money: valid.filter((l) => l.method !== STORE_CREDIT),
    };
}

/** Le résumé que porte `sales.payment_method` (cf. PaymentMethod::summarize). */
export function summarizeMethod(money: PaymentLine[], remaining: number): string {
    if (remaining > 0) return 'credit';
    const methods = [...new Set(money.filter((l) => l.amount > 0).map((l) => l.method))];
    if (methods.length === 0) return 'cash';
    return methods.length === 1 ? methods[0] : 'multiple';
}

/**
 * Les billets qu'un client tend le plus souvent pour `amount` : le millier supérieur,
 * puis les multiples de 5 000 et 10 000 au-dessus. 75 000 → 76 000, 80 000.
 */
export function quickAmounts(amount: number, max = 2): number[] {
    if (!(amount > 0)) return [];
    const above = (step: number) => Math.floor(amount / step) * step + step;
    return [...new Set([1000, 5000, 10000].map(above))].slice(0, max);
}

/**
 * Une touche du pavé numérique appliquée au montant saisi (en texte, pour garder les
 * zéros tapés). « back » efface un chiffre ; le montant ne commence jamais par un zéro.
 */
export function pressKey(current: string, key: string): string {
    if (key === 'back') return current.slice(0, -1);
    const next = (current === '0' ? '' : current) + key;
    const trimmed = next.replace(/^0+(?=\d)/, '');
    return trimmed.length > 12 ? current : trimmed;
}
