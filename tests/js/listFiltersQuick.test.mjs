import { test } from 'node:test';
import assert from 'node:assert/strict';
import { onlyQuickChanged } from '../../resources/js/Composables/useListFilters.js';

test('a change of the search alone is quick', () => {
    assert.ok(onlyQuickChanged({ search: 'ab', status: ['1'] }, { search: 'a', status: ['1'] }, ['search']));
    assert.ok(onlyQuickChanged({ search: 'a' }, {}, ['search']));
    assert.ok(onlyQuickChanged({}, { search: 'a' }, ['search']));
});

test('any other change, or none, reloads everything', () => {
    assert.ok(!onlyQuickChanged({ search: 'a', status: ['2'] }, { search: 'a', status: ['1'] }, ['search']));
    assert.ok(!onlyQuickChanged({ search: 'ab', status: ['2'] }, { search: 'a', status: ['1'] }, ['search']));
    assert.ok(!onlyQuickChanged({ search: 'a' }, { search: 'a' }, ['search']));
});
