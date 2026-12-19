import { test } from 'node:test';
import assert from 'node:assert/strict';
import { statementSubs, syncTicked } from '../../resources/js/lib/paymentsStatement.js';

test('a new row comes in ticked, a gone row drops out, an untick is kept', () => {
    // 3 was unticked by the user; 1 was removed; 4 was just assigned.
    assert.deepEqual(syncTicked([1, 2], [1, 2, 3], [2, 3, 4]), [2, 4]);
});

test('the same rows again keep the choice', () => {
    assert.deepEqual(syncTicked([1], [1, 2], [1, 2]), [1]);
    assert.deepEqual(syncTicked([], [1, 2], [1, 2]), []);
});

test('the statement lists the ticked rows in screen order', () => {
    assert.deepEqual(statementSubs([3, 1], [1, 2, 3]), [1, 3]);
    assert.deepEqual(statementSubs([], [1, 2]), []);
    assert.deepEqual(statementSubs([9], [1, 2]), []);
});
