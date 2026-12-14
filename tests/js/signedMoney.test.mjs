import { test } from 'node:test';
import assert from 'node:assert/strict';
import { signedMoney } from '../../resources/js/lib/signedMoney.js';

const format = (n) => n.toFixed(2);

test('a deduction reads with its minus sign first', () => {
    assert.equal(signedMoney('-200.00', format), '-200.00');
});

test('a bonus reads with a plus sign first', () => {
    assert.equal(signedMoney('300', format), '+300.00');
});

test('zero has no sign', () => {
    assert.equal(signedMoney('0.00', format), '0.00');
    assert.equal(signedMoney(null, format), '0.00');
});

test('the number itself is formatted without its sign', () => {
    const seen = [];
    signedMoney(-1234.5, (n) => { seen.push(n); return String(n); });
    assert.deepEqual(seen, [1234.5]);
});
