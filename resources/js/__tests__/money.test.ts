import { describe, it, expect } from 'vitest';
import { formatMoney } from '@/utils/money';
import { isInCoteDIvoire, shopLabel } from '@/utils/shop';

const plain = (value: string) => value.replace(/[\u202f\u00a0]/g, ' ');

describe('formatMoney', () => {
    it('écrit FCFA pour les deux francs, décimales seulement si besoin', () => {
        expect(plain(formatMoney(24350, 'XOF'))).toBe('24 350 FCFA');
        expect(plain(formatMoney(24350.5, 'XAF'))).toBe('24 350,50 FCFA');
        expect(plain(formatMoney(12, 'EUR'))).toBe('12 €');
        expect(formatMoney(-0.001, 'XOF')).toBe('0 FCFA');
        expect(formatMoney(NaN, 'XOF')).toBe('0 FCFA');
    });

    it('accepte les décimaux que Laravel envoie en texte', () => {
        // Régression : la liste des produits affichait « 0 FCFA » partout.
        expect(plain(formatMoney('5950.00', 'XOF'))).toBe('5 950 FCFA');
        expect(formatMoney(null, 'XOF')).toBe('0 FCFA');
    });
});

describe('shopLabel', () => {
    const name = 'QUINCAPLUS';

    it('laisse un nom unique tel quel', () => {
        const shops = [{ id: 1, name, city: 'Abidjan' }, { id: 2, name: 'Autre', city: 'Abidjan' }];
        expect(shopLabel(shops[0], shops)).toBe(name);
    });

    it('distingue par la ville, sinon par le numéro', () => {
        const cities = [{ id: 1, name, city: 'Abidjan' }, { id: 2, name, city: 'Bouaké' }];
        expect(cities.map((s) => shopLabel(s, cities))).toEqual([`${name} (Abidjan)`, `${name} (Bouaké)`]);

        const same = [{ id: 1, name, city: 'Abidjan' }, { id: 2, name, city: 'abidjan' }];
        expect(same.map((s) => shopLabel(s, same))).toEqual([`${name} (n° 1)`, `${name} (n° 2)`]);

        const missing = [{ id: 1, name, city: 'Abidjan' }, { id: 2, name }];
        expect(shopLabel(missing[0], missing)).toBe(`${name} (n° 1)`);
    });
});

describe('isInCoteDIvoire', () => {
    it('reconnaît les écritures du pays', () => {
        for (const country of ["Côte d'Ivoire", 'Côte-d’Ivoire', 'Ivory Coast', 'CI']) expect(isInCoteDIvoire(country)).toBe(true);
        for (const country of ['Cameroun', '', null, undefined]) expect(isInCoteDIvoire(country)).toBe(false);
    });
});
