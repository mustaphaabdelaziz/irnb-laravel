import { test } from 'node:test';
import assert from 'node:assert/strict';
import { HANDOUT_STATES, rowPayload, stateColor, togglePiece } from '../../resources/js/lib/handouts.js';

test('the three states, in order', () => {
    assert.deepEqual(HANDOUT_STATES, ['not_taken', 'partial', 'taken']);
    assert.equal(stateColor('taken'), 'emerald');
    assert.equal(stateColor('partial'), 'amber');
    assert.equal(stateColor('not_taken'), 'slate');
});

test('togglePiece adds or removes one id and keeps the list sorted', () => {
    assert.deepEqual(togglePiece([3, 1], 2), [1, 2, 3]);
    assert.deepEqual(togglePiece([1, 2, 3], 2), [1, 3]);
});

test('rowPayload sends only what the server saves', () => {
    const row = { id: 9, piece_ids: [1], taken_at: '2026-09-01', size: 'M', shirt_number: '10', note: null, state: 'partial', player: {} };
    assert.deepEqual(rowPayload(row, { piece_ids: [1, 2] }), {
        piece_ids: [1, 2], taken_at: '2026-09-01', size: 'M', shirt_number: '10', note: null,
    });
});
