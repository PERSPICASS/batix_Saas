/**
 * Un produit dans une liste de choix : son nom, et sa référence dessous. Un catalogue porte
 * souvent plusieurs articles du même nom (marques ou tailles différentes) ; seule la
 * référence les distingue.
 */
export default function ProductChoiceLabel({ name, sku }: { name: string; sku?: string | null }) {
    return (
        <span className="min-w-0">
            <span className="block">{name}</span>
            {sku && <span className="block truncate text-xs text-slate-500 dark:text-slate-400">{sku}</span>}
        </span>
    );
}
