import { test } from 'node:test';
import assert from 'node:assert/strict';
import { tagText } from '../../resources/js/lib/serviceTags.js';

const lookups = {
    branches: [{ id: 1, name: 'Natation' }],
    categories: [{ id: 5, name: 'U12' }],
    groups: [{ id: 9, name: 'Groupe A' }],
};

test('names the tags in branch, category, group order', () => {
    assert.equal(tagText({ branch_id: 1, category_id: 5, group_id: 9 }, lookups), 'Natation · U12 · Groupe A');
});

test('skips empty and unknown tags', () => {
    assert.equal(tagText({ branch_id: null, category_id: 5, group_id: 404 }, lookups), 'U12');
    assert.equal(tagText({}, lookups), '');
});

test('takes another separator', () => {
    assert.equal(tagText({ branch_id: 1, category_id: 5 }, lookups, ' / '), 'Natation / U12');
});
