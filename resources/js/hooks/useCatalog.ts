/**
 * Le catalogue d'un formulaire (facture, devis, bon de commande, précommande) arrive après
 * la page (Inertia::defer) : la page s'ouvre tout de suite, sans des milliers de produits
 * dans son HTML. `fallback` : les produits déjà sur le document, à montrer en attendant.
 */
export function useCatalog<T>(products: T[] | undefined, fallback: T[] = []): { products: T[]; loading: boolean } {
    return { products: products ?? fallback, loading: products === undefined };
}
