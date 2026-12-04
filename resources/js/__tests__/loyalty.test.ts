import { describe, expect, it } from 'vitest';
import { loyaltyProblem, maxRedeemablePoints, pointsEarned } from '@/utils/checkout';

// Le barème par défaut : 1 point par 1 000 payés, 1 point = 10, utilisable dès 100.
const rules = { earn_per: 1000, point_value: 10, min_redeem: 100 };

describe('maxRedeemablePoints', () => {
    it('is the balance when the sale is big enough', () => {
        expect(maxRedeemablePoints(150, rules, 10000)).toBe(150);
    });

    it('never pays more than what is due', () => {
        // 1 250 dus : 125 points au plus, même avec 300 en poche.
        expect(maxRedeemablePoints(300, rules, 1250)).toBe(125);
        expect(maxRedeemablePoints(300, rules, 1255)).toBe(125);
    });

    it('is zero under the minimum', () => {
        expect(maxRedeemablePoints(99, rules, 10000)).toBe(0);
        expect(maxRedeemablePoints(500, rules, 900)).toBe(0);   // 90 points payeraient tout
        expect(maxRedeemablePoints(500, rules, 0)).toBe(0);
    });
});

describe('loyaltyProblem', () => {
    it('accepts points within the rules', () => {
        expect(loyaltyProblem(0, 0, rules, 10000)).toBeNull();
        expect(loyaltyProblem(100, 150, rules, 1000)).toBeNull();   // exactement le dû
    });

    it('names what is wrong', () => {
        expect(loyaltyProblem(50, 150, rules, 10000)).toBe('min');
        expect(loyaltyProblem(200, 150, rules, 10000)).toBe('balance');
        expect(loyaltyProblem(150, 150, rules, 1000)).toBe('due');
    });
});

describe('pointsEarned', () => {
    it('counts whole slices of what is paid', () => {
        expect(pointsEarned(25500, rules)).toBe(25);
        expect(pointsEarned(999, rules)).toBe(0);
        expect(pointsEarned(3000, rules)).toBe(3);   // pas 2,999… arrondi en dessous
        expect(pointsEarned(-500, rules)).toBe(0);
    });
});
