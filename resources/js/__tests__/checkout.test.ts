import { describe, expect, it } from 'vitest';
import { pressKey, quickAmounts, settle, summarizeMethod } from '@/utils/checkout';

describe('settle', () => {
    it('gives the change back in cash when the customer hands over more', () => {
        const s = settle(75000, [{ method: 'cash', amount: 80000 }]);
        expect(s).toMatchObject({ received: 80000, remaining: 0, change: 5000, nonCashOverflow: 0 });
    });

    it('splits a sale between Wave and cash, change coming out of the cash', () => {
        const s = settle(75000, [{ method: 'wave', amount: 50000 }, { method: 'cash', amount: 30000 }]);
        expect(s).toMatchObject({ received: 80000, remaining: 0, change: 5000, nonCashOverflow: 0 });
    });

    it('flags a non-cash overpayment: Wave does not give change', () => {
        expect(settle(75000, [{ method: 'wave', amount: 80000 }]).nonCashOverflow).toBe(5000);
    });

    it('leaves a remaining balance, which makes a credit sale', () => {
        expect(settle(75000, [{ method: 'orange_money', amount: 20000 }]).remaining).toBe(55000);
    });

    it('counts store credit as received but keeps it out of the money sent', () => {
        const s = settle(75000, [{ method: 'store_credit', amount: 25000 }, { method: 'cash', amount: 50000 }]);
        expect(s.remaining).toBe(0);
        expect(s.storeCredit).toBe(25000);
        expect(s.money).toEqual([{ method: 'cash', amount: 50000 }]);
    });

    it('owes the customer money on a cheaper exchange even with nothing paid', () => {
        expect(settle(-2000, []).change).toBe(2000);
    });

    it('ignores empty lines', () => {
        expect(settle(1000, [{ method: 'wave', amount: 0 }]).money).toEqual([]);
    });
});

describe('summarizeMethod', () => {
    it('names a single method, « multiple » for several, « credit » when something is left', () => {
        expect(summarizeMethod([{ method: 'wave', amount: 10 }], 0)).toBe('wave');
        expect(summarizeMethod([{ method: 'wave', amount: 10 }, { method: 'cash', amount: 5 }], 0)).toBe('multiple');
        expect(summarizeMethod([{ method: 'wave', amount: 10 }], 5)).toBe('credit');
        expect(summarizeMethod([], 0)).toBe('cash');
    });
});

describe('quickAmounts', () => {
    it('suggests the notes a customer usually hands over', () => {
        expect(quickAmounts(75000)).toEqual([76000, 80000]);
        expect(quickAmounts(2350)).toEqual([3000, 5000]);
        expect(quickAmounts(0)).toEqual([]);
    });
});

describe('pressKey', () => {
    it('types digits, double zero and backspace', () => {
        expect(pressKey('', '7')).toBe('7');
        expect(pressKey('75', '00')).toBe('7500');
        expect(pressKey('0', '5')).toBe('5');
        expect(pressKey('', '00')).toBe('0');
        expect(pressKey('750', 'back')).toBe('75');
    });
});
