import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { transactionPayload } from '../../resources/js/lib/transactionPayload.js';

const data = { title: 'x', reason: 'wrong amount', related_entity_id: '', supplier_id: '', board_meeting_id: '' };

test('correct mode sends the reason and with_copy', () => {
    const p = transactionPayload(data, { isEdit: true, isCorrect: true });
    assert.equal(p.reason, 'wrong amount');
    assert.equal(p.with_copy, true);
    assert.equal(p._method, undefined);
});

test('create and edit do not send a reason', () => {
    assert.equal('reason' in transactionPayload(data), false);
    const edit = transactionPayload(data, { isEdit: true });
    assert.equal('reason' in edit, false);
    assert.equal(edit._method, 'put');
});

test('the form declares reason from the cancelReason prop', () => {
    const src = readFileSync(new URL('../../resources/js/Pages/Transactions/Partials/TransactionForm.vue', import.meta.url), 'utf8');
    assert.match(src, /reason:\s*props\.cancelReason \?\? ''/);
    assert.match(src, /transactionPayload\(data/);
});
