import test from 'node:test';
import assert from 'node:assert/strict';
import { bandLabel, bornYears } from '../../resources/js/lib/categoryBand.js';

test('bandLabel', () => {
    assert.equal(bandLabel(15, 16), '\u206615–16\u2069');
    assert.equal(bandLabel(17, null), '\u206617+\u2069');
    assert.equal(bandLabel(null, 12), '\u2066≤ 12\u2069');
    assert.equal(bandLabel(null, null), '—');
    assert.equal(bandLabel(10, 10), '\u206610\u2069');
});

test('bornYears follows the season start year', () => {
    assert.deepEqual(bornYears(15, 16, 2026), { from: 2010, to: 2011 });
    assert.deepEqual(bornYears(17, null, 2026), { from: null, to: 2009 });
    assert.deepEqual(bornYears(null, 12, 2026), { from: 2014, to: null });
    assert.equal(bornYears(null, null, 2026), null);
});
