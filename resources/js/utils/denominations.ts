/**
 * Les billets et pièces en circulation, pour le billetage de la clôture, du plus gros au
 * plus petit. Une devise absente d'ici se clôture en saisissant le total.
 */
const DENOMINATIONS: Record<string, number[]> = {
    // Franc CFA (UEMOA et CEMAC) : mêmes valeurs faciales.
    XOF: [10000, 5000, 2000, 1000, 500, 250, 200, 100, 50, 25, 10, 5],
    XAF: [10000, 5000, 2000, 1000, 500, 100, 50, 25, 10, 5, 2, 1],
    GNF: [20000, 10000, 5000, 2000, 1000, 500],
    NGN: [1000, 500, 200, 100, 50, 20, 10, 5],
    GHS: [200, 100, 50, 20, 10, 5, 2, 1, 0.5, 0.2, 0.1],
    EUR: [500, 200, 100, 50, 20, 10, 5, 2, 1, 0.5, 0.2, 0.1, 0.05, 0.02, 0.01],
    USD: [100, 50, 20, 10, 5, 2, 1, 0.25, 0.1, 0.05, 0.01],
};

export function denominationsFor(currency: string): number[] | null {
    return DENOMINATIONS[currency.toUpperCase()] ?? null;
}

/** Le total d'un billetage : coupure × nombre, en centimes pour éviter 0,1 + 0,2. */
export function breakdownTotal(counts: Record<string, number | string>): number {
    const cents = Object.entries(counts).reduce((sum, [denomination, count]) => {
        const n = Math.max(0, Math.floor(Number(count) || 0));
        return sum + Math.round(Number(denomination) * 100) * n;
    }, 0);
    return cents / 100;
}

/** Les seules coupures comptées (nombre > 0), entières, prêtes à envoyer. */
export function cleanBreakdown(counts: Record<string, number | string>): Record<string, number> {
    return Object.fromEntries(
        Object.entries(counts)
            .map(([d, c]) => [d, Math.max(0, Math.floor(Number(c) || 0))] as const)
            .filter(([, c]) => c > 0),
    );
}
