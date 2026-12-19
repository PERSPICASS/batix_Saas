/**
 * La marge d'un produit, sur le prix de vente HT : la définition de la fiche produit et des
 * Analyses. Null tant que les deux prix ne sont pas saisis.
 */
export function profitMargin(purchasePrice: string, sellingPrice: string): { amount: number; percentage: number } | null {
    const purchase = parseFloat(purchasePrice) || 0;
    const selling = parseFloat(sellingPrice) || 0;
    if (purchase <= 0 || selling <= 0) return null;

    return { amount: selling - purchase, percentage: ((selling - purchase) / selling) * 100 };
}
