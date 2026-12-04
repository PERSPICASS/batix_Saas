import { describe, expect, it } from 'vitest';
import { breakdownTotal, cleanBreakdown, denominationsFor } from '@/utils/denominations';

describe('billetage', () => {
    it('additionne coupure × nombre', () => {
        expect(breakdownTotal({ 10000: 3, 5000: 1, 500: 4, 25: 2 })).toBe(37050);
    });

    it('ne se trompe pas sur les centimes', () => {
        // 0,1 + 0,2 en flottants vaudrait 0,30000000000000004.
        expect(breakdownTotal({ 0.1: 1, 0.2: 1 })).toBe(0.3);
        expect(breakdownTotal({ 0.05: 3, 0.01: 7 })).toBe(0.22);
    });

    it('ignore les saisies vides, négatives ou décimales', () => {
        expect(breakdownTotal({ 1000: '', 500: -2, 100: '2.7', 50: 'abc' })).toBe(200);
    });

    it("n'envoie que les coupures comptées", () => {
        expect(cleanBreakdown({ 10000: '2', 5000: '', 1000: 0, 25: '3' })).toEqual({ 10000: 2, 25: 3 });
    });

    it('connaît le franc CFA, pas une devise inconnue', () => {
        expect(denominationsFor('xof')?.[0]).toBe(10000);
        expect(denominationsFor('ZZZ')).toBeNull();
    });
});
