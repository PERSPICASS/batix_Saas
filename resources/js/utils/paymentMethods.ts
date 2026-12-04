/**
 * Moyens d'encaissement proposés en caisse, dans l'ordre d'affichage.
 * Miroir de App\Support\PaymentMethod::MONEY (sans l'ancien « mobile » générique, qui
 * reste lisible sur les anciennes ventes mais n'est plus proposé).
 */
export const MONEY_METHODS = [
    'cash', 'orange_money', 'mtn_momo', 'moov_money', 'wave', 'card', 'check', 'transfer',
] as const;

/** Les opérateurs dont le paiement porte une référence de transaction. */
export const MOBILE_MONEY_METHODS: readonly string[] = ['orange_money', 'mtn_momo', 'moov_money', 'wave'];

export type MoneyMethod = (typeof MONEY_METHODS)[number];

/** Résumés possibles d'une vente, pour les filtres : chaque moyen, plus les anciens. */
export const SALE_METHODS = [...MONEY_METHODS, 'mobile', 'multiple', 'credit'] as const;
