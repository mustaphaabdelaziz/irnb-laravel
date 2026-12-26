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

test('a branch change orphans only a category that fitted before', async () => {
    const { categoryOrphaned } = await import('../../resources/js/lib/serviceTags.js');
    // 1 → 2: the branch-1 category no longer fits.
    assert.equal(categoryOrphaned(cats, 1, 2, 1), true);
    // Owner-less categories fit everywhere.
    assert.equal(categoryOrphaned(cats, 1, 2, 3), false);
    // A stored inactive category never fitted: loading its record keeps it.
    assert.equal(categoryOrphaned(cats, null, 1, 4), false);
    assert.equal(categoryOrphaned(cats, 1, 2, null), false);
});

// A service lists several branches, categories and groups (2026-12-26).
const many = {
    branches: [{ id: 1, name: 'Natation' }, { id: 2, name: 'Football' }],
    categories: [{ id: 5, name: 'Juniors' }, { id: 6, name: 'Seniors' }],
    groups: [{ id: 9, name: 'Groupe 1' }, { id: 10, name: 'Groupe 2' }],
};

test('names a service lists in branch, category, group order', async () => {
    const { serviceTagText } = await import('../../resources/js/lib/serviceTags.js');
    assert.equal(
        serviceTagText({ branch_ids: [1, 2], category_ids: [5, 6], group_ids: [9, 10] }, many),
        'Natation, Football · Juniors, Seniors · Groupe 1, Groupe 2',
    );
});

test('a service text skips unknown ids and empty lists', async () => {
    const { serviceTagText } = await import('../../resources/js/lib/serviceTags.js');
    assert.equal(serviceTagText({ branch_ids: [404], category_ids: [6, 404], group_ids: [] }, many), 'Seniors');
    assert.equal(serviceTagText({}, many), '');
    assert.equal(serviceTagText({ branch_ids: [2, 1] }, many, ' / '), 'Football, Natation');
});

test('a new trip takes a tag only when the list has exactly one', async () => {
    const { prefill } = await import('../../resources/js/lib/serviceTags.js');
    assert.equal(prefill([7]), 7);
    assert.equal(prefill([7, 8]), null);
    assert.equal(prefill([]), null);
    assert.equal(prefill(undefined), null);
});

test('a limit list narrows the options but keeps the current value', async () => {
    const { limitOptions } = await import('../../resources/js/lib/serviceTags.js');
    const options = [{ id: 1 }, { id: 2 }, { id: 3 }];
    assert.deepEqual(limitOptions(options, [], null).map((o) => o.id), [1, 2, 3]);
    assert.deepEqual(limitOptions(options, undefined, null).map((o) => o.id), [1, 2, 3]);
    assert.deepEqual(limitOptions(options, [2, 3], null).map((o) => o.id), [2, 3]);
    assert.deepEqual(limitOptions(options, ['2'], 1).map((o) => o.id), [1, 2]);
});

test('the service form offers the groups of the ticked categories and branches', async () => {
    const { groupsForLists } = await import('../../resources/js/lib/serviceTags.js');
    const groups = [
        { id: 7, branch_id: 1, category_id: 1 },
        { id: 8, branch_id: null, category_id: 1 },
        { id: 9, branch_id: 2, category_id: 2 },
        { id: 10, branch_id: 1, category_id: 3 },
    ];
    assert.deepEqual(groupsForLists(groups, [], []).map((g) => g.id), []);
    assert.deepEqual(groupsForLists(groups, [], [1, 2]).map((g) => g.id), [7, 8, 9]);
    assert.deepEqual(groupsForLists(groups, [1], [1, 2]).map((g) => g.id), [7, 8]);
});

test('unticking drops only the ticks that fitted before and no longer fit', async () => {
    const { keptTicks } = await import('../../resources/js/lib/serviceTags.js');
    const before = new Set([1, 2, 3]);
    const now = new Set([1]);
    // 4 never fitted (a stored inactive category): it stays.
    assert.deepEqual(keptTicks([1, 2, 4], (id) => before.has(id), (id) => now.has(id)), [1, 4]);
});

// The same rules as Service::prefillTags() (PHP): every prefilled tag is one the pickers show.
const tagLookups = {
    categories: [{ id: 5, branch_id: 1 }, { id: 6, branch_id: 1 }, { id: 7, branch_id: null }],
    groups: [{ id: 9, branch_id: 1, category_id: 5 }, { id: 10, branch_id: 1, category_id: 6 }],
};

test('a single group brings its category and branch', async () => {
    const { prefillTags } = await import('../../resources/js/lib/serviceTags.js');
    assert.deepEqual(prefillTags({ branch_ids: [], category_ids: [], group_ids: [9] }, tagLookups), { branch_id: 1, category_id: 5, group_id: 9 });
    assert.deepEqual(prefillTags({ branch_ids: [1, 2], category_ids: [5, 6], group_ids: [9] }, tagLookups), { branch_id: 1, category_id: 5, group_id: 9 });
});

test('a single category brings its branch; several of each prefill nothing', async () => {
    const { prefillTags } = await import('../../resources/js/lib/serviceTags.js');
    assert.deepEqual(prefillTags({ branch_ids: [1, 2], category_ids: [6], group_ids: [9, 10] }, tagLookups), { branch_id: 1, category_id: 6, group_id: null });
    assert.deepEqual(prefillTags({ branch_ids: [1, 2], category_ids: [5, 6], group_ids: [9, 10] }, tagLookups), { branch_id: null, category_id: null, group_id: null });
    assert.deepEqual(prefillTags({}, tagLookups), { branch_id: null, category_id: null, group_id: null });
});

test('mismatching single tags are dropped, an owner-less category fits any branch', async () => {
    const { prefillTags } = await import('../../resources/js/lib/serviceTags.js');
    // The category belongs to branch 1, the only branch listed is 2: category and group go.
    assert.deepEqual(prefillTags({ branch_ids: [2], category_ids: [5], group_ids: [9] }, tagLookups), { branch_id: 2, category_id: null, group_id: null });
    // The group belongs to another category: only the group goes.
    assert.deepEqual(prefillTags({ branch_ids: [], category_ids: [6], group_ids: [9] }, tagLookups), { branch_id: 1, category_id: 6, group_id: null });
    assert.deepEqual(prefillTags({ branch_ids: [2], category_ids: [7], group_ids: [] }, tagLookups), { branch_id: 2, category_id: 7, group_id: null });
});
