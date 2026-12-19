import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    FAMILY_FILTERS, FAMILY_I18N_KEYS, PARENT_STATES, PARENTS_STATES,
    familyFilterKey, familyValueKey, fatherStatusKey, hasFamilySituation,
    isOrphan, motherStatusKey, orphanKey, parentsStatusKey,
} from '../../resources/js/lib/familySituation.js';

const load = (l) => JSON.parse(readFileSync(new URL(`../../resources/js/i18n/${l}.json`, import.meta.url)));

test('the stored values, in the order the selects show them', () => {
    assert.deepEqual(PARENT_STATES, ['alive', 'deceased']);
    assert.deepEqual(PARENTS_STATES, ['married', 'divorced', 'separated']);
    assert.deepEqual(FAMILY_FILTERS, ['orphan_father', 'orphan_mother', 'orphan', 'parents_apart']);
});

test('a player is an orphan when either parent is deceased', () => {
    assert.equal(isOrphan({ father_status: 'deceased', mother_status: 'alive' }), true);
    assert.equal(isOrphan({ father_status: null, mother_status: 'deceased' }), true);
    assert.equal(isOrphan({ father_status: 'alive', mother_status: 'alive', parents_status: 'divorced' }), false);
    assert.equal(isOrphan({}), false);
    assert.equal(isOrphan(null), false);
});

test('the situation counts as filled when any of the three is set', () => {
    assert.equal(hasFamilySituation({ parents_status: 'married' }), true);
    assert.equal(hasFamilySituation({ father_status: 'alive' }), true);
    assert.equal(hasFamilySituation({ father_status: null, mother_status: '', parents_status: null }), false);
    assert.equal(hasFamilySituation(undefined), false);
});

test('the orphan badge agrees with the player gender', () => {
    assert.equal(orphanKey({ gender: 'Female' }), 'family.orphan_female');
    assert.equal(orphanKey({ gender: 'Male' }), 'family.orphan');
    assert.equal(orphanKey({}), 'family.orphan');
});

test('each value has its own label key; anything else has none', () => {
    assert.equal(fatherStatusKey('deceased'), 'family.father.deceased');
    assert.equal(motherStatusKey('deceased'), 'family.mother.deceased');
    assert.equal(parentsStatusKey('separated'), 'family.parents.separated');
    assert.equal(familyFilterKey('parents_apart'), 'family.filter_parents_apart');
    assert.equal(fatherStatusKey('divorced'), null);
    assert.equal(parentsStatusKey('constructor'), null);
    assert.equal(fatherStatusKey(null), null);
});

test('familyValueKey labels the three family columns of the merge page only', () => {
    assert.equal(familyValueKey('father_status', 'alive'), 'family.father.alive');
    assert.equal(familyValueKey('mother_status', 'alive'), 'family.mother.alive');
    assert.equal(familyValueKey('parents_status', 'married'), 'family.parents.married');
    assert.equal(familyValueKey('gender', 'Male'), null);
});

test('every family key exists in ar, en and fr', () => {
    const used = [
        ...PARENT_STATES.flatMap((v) => [fatherStatusKey(v), motherStatusKey(v)]),
        ...PARENTS_STATES.map(parentsStatusKey),
        ...FAMILY_FILTERS.map(familyFilterKey),
        'family.orphan', 'family.orphan_female',
    ];
    for (const key of used) assert.ok(FAMILY_I18N_KEYS.includes(key), `${key} listed`);
    for (const locale of ['ar', 'en', 'fr']) {
        const messages = load(locale);
        for (const key of FAMILY_I18N_KEYS) {
            assert.equal(typeof messages[key], 'string', `[${locale}] ${key}`);
            assert.ok(messages[key].trim() !== '', `[${locale}] ${key} is empty`);
        }
    }
});

test('the merge page names the three family fields in ar, en and fr', () => {
    for (const locale of ['ar', 'en', 'fr']) {
        const messages = load(locale);
        for (const field of ['father_status', 'mother_status', 'parents_status']) {
            assert.equal(typeof messages[`dup.field.${field}`], 'string', `[${locale}] dup.field.${field}`);
        }
    }
});
