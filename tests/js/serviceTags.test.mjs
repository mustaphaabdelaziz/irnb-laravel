import { test } from 'node:test';
import assert from 'node:assert/strict';
import { categoriesForBranch } from '../../resources/js/lib/categoryPicker.js';
import { groupsFor } from '../../resources/js/lib/groupPicker.js';
import { categoryFits, tagBranch, tagText } from '../../resources/js/lib/serviceTags.js';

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

const cats = [
    { id: 1, branch_id: 1, is_active: true },
    { id: 2, branch_id: 2, is_active: true },
    { id: 3, branch_id: null, is_active: true },
    { id: 4, branch_id: 1, is_active: false },
];
const grps = [{ id: 7, branch_id: 1, category_id: 1, name: 'G' }, { id: 8, branch_id: null, category_id: 1, name: 'Club' }];

test('a single-branch club works with its only branch', () => {
    assert.equal(tagBranch([{ id: 1 }], null), 1);
    assert.equal(tagBranch([{ id: 1 }, { id: 2 }], null), null);
    assert.equal(tagBranch([{ id: 1 }], 5), 5);
    assert.deepEqual(groupsFor(grps, tagBranch([{ id: 1 }], null), 1).map((g) => g.id), [7]);
    assert.deepEqual(groupsFor(grps, tagBranch([{ id: 1 }, { id: 2 }], null), 1).map((g) => g.id), [8]);
});

test('a category of another branch no longer fits; owner-less and own ones do', () => {
    assert.equal(categoryFits(cats, 1, 2), false);
    assert.equal(categoryFits(cats, 1, 1), true);
    assert.equal(categoryFits(cats, 1, 3), true);
    assert.equal(categoryFits(cats, 1, null), true);
});

test('only the visible list keeps a stored inactive category', () => {
    assert.equal(categoryFits(cats, 1, 4), false);
    assert.ok(categoriesForBranch(cats, 1, [4]).some((c) => c.id === 4));
});
