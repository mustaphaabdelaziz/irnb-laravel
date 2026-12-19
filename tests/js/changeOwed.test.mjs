import { test } from 'node:test';
import assert from 'node:assert/strict';
import { applyCap, openObligations, round2 } from '../../resources/js/lib/changeOwed.js';

test('round2 rounds money to cents', () => {
    assert.equal(round2('10.005'), 10.01);
    assert.equal(round2(null), 0);
});

test('open obligations: only what still owes, oldest season first, then the order added', () => {
    const subs = [
        { id: 3, year: 2026, remaining_amount: '300.00', label: 'C' },
        { id: 1, year: 2025, remaining_amount: '0.00', label: 'Paid' },
        { id: 2, year: 2025, remaining_amount: '200.00', subscription: { name: 'Annual', year_label: '2024/2025' } },
    ];
    assert.deepEqual(openObligations(subs), [
        { id: 2, due: 200, name: 'Annual', year: '2024/2025' },
        { id: 3, due: 300, name: 'C', year: 2026 },
    ]);
});

test('the change pays at most what it holds and what the ticked lines owe', () => {
    assert.equal(applyCap(500, [{ due: 200 }, { due: 100 }]), 300);
    assert.equal(applyCap(250, [{ due: 200 }, { due: 100 }]), 250);
    assert.equal(applyCap(500, []), 0);
});
