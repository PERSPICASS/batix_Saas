interface NamedShop {
    id: number | string;
    name: string;
    city?: string | null;
}

/**
 * Le nom d'une boutique dans une liste. Deux boutiques peuvent porter le même nom : on ajoute
 * alors ce qui les distingue, la ville si elle suffit, sinon leur numéro.
 */
export function shopLabel(shop: NamedShop, shops: NamedShop[]): string {
    const twins = shops.filter((other) => other.name.trim() === shop.name.trim());
    if (twins.length < 2) return shop.name;

    const distinctCities = new Set(twins.map((twin) => twin.city?.trim().toLowerCase() || ''));
    const byCity = shop.city && distinctCities.size === twins.length && !distinctCities.has('');

    return `${shop.name} (${byCity ? shop.city : `n° ${shop.id}`})`;
}

/** Même règle que Shop::isInCoteDIvoire() : le pays est un nom saisi, pas un code ISO. */
export function isInCoteDIvoire(country?: string | null): boolean {
    const letters = (country ?? '').normalize('NFD').replace(/\p{Diacritic}/gu, '').toLowerCase().replace(/[^a-z]/g, '');

    return ['cotedivoire', 'ivorycoast', 'ci', 'civ'].includes(letters);
}
