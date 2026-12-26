import { test } from 'node:test';
import assert from 'node:assert/strict';
import { bulkPayload, isoWeekday, toItems } from '../../resources/js/lib/serviceBulk.js';

const row = (key, extra = {}) => ({
    key, date: '2026-12-01', linked_type: null, linked_id: null, label: '',
    branch_id: 1, category_id: 5, group_id: null, logged: false, ...extra,
});

test('isoWeekday reads Monday as 1 and Sunday as 7, whatever the timezone', () => {
    assert.equal(isoWeekday('2026-12-07'), 1);
    assert.equal(isoWeekday('2026-12-01'), 2);
    assert.equal(isoWeekday('2026-12-06'), 7);
});

test('toItems ticks every row not yet logged and starts with an empty note', () => {
    const items = toItems([row('date:2026-12-01', { price: '1500.00' }), row('date:2026-12-08', { logged: true })]);
    assert.deepEqual(items.map((i) => [i.key, i.ticked, i.note, i.price]), [
        ['date:2026-12-01', true, '', '1500.00'],
        ['date:2026-12-08', false, '', ''],
    ]);
});

test('toItems keeps the edits of rows that come back, and drops them once a row is logged', () => {
    const before = toItems([row('a'), row('b')]);
    Object.assign(before[0], { ticked: false, note: 'Aller', price: '900', group_id: 9 });
    Object.assign(before[1], { note: 'Retour' });

    const again = toItems([row('a', { price: '1500.00' }), row('b', { logged: true }), row('c')], before);

    assert.deepEqual([again[0].ticked, again[0].note, again[0].price, again[0].group_id], [false, 'Aller', '900', 9]);
    assert.deepEqual([again[1].ticked, again[1].note], [false, '']);
    assert.deepEqual([again[2].ticked, again[2].note], [true, '']);
});

test('bulkPayload sends ticked rows only, and a price only for Finance → view', () => {
    const items = toItems([
        row('training_session:4', { linked_type: 'training_session', linked_id: 4, price: '1500.00' }),
        row('date:2026-12-03', { date: '2026-12-03', linked_id: 77, price: '1500.00' }),
        row('date:2026-12-08', { logged: true }),
        row('date:2026-12-10'),
    ]);
    items[1].note = 'Piscine';
    items[3].ticked = false;

    assert.deepEqual(bulkPayload(items, true), [
        { linked_type: 'training_session', linked_id: 4, date: '2026-12-01', branch_id: 1, category_id: 5, group_id: null, note: null, price: '1500.00' },
        { linked_type: null, linked_id: null, date: '2026-12-03', branch_id: 1, category_id: 5, group_id: null, note: 'Piscine', price: '1500.00' },
    ]);
    assert.equal('price' in bulkPayload(items, false)[0], false);
});

test('toItems gives a returning row the new server tags unless the user edited them', () => {
    const before = toItems([row('a'), row('b')]);
    before[0].group_id = 9; // edited
    // b keeps its old tags untouched.

    const again = toItems([row('a', { category_id: 6 }), row('b', { category_id: 6 })], before);

    assert.deepEqual([again[0].category_id, again[0].group_id], [6, 9]);
    assert.deepEqual([again[1].category_id, again[1].group_id], [6, null]);
    assert.deepEqual(again[1].origin, { branch_id: 1, category_id: 6, group_id: null });
});

test('toItems pre-ticks at most maxTicked rows, first ones first, never logged ones', () => {
    const rows = [row('a'), row('b', { logged: true }), row('c'), row('d'), row('e')];
    const items = toItems(rows, [], 2);

    assert.deepEqual(items.map((i) => i.ticked), [true, false, true, false, false]);
});
