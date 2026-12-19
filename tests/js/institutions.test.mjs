import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    INSTITUTION_TYPES,
    findDuplicate,
    institutionLabel,
    institutionOptions,
    levelToInstitutionType,
} from '../../resources/js/lib/institutions.js';

test('the five institution types, in school order', () => {
    assert.deepEqual(INSTITUTION_TYPES, ['primary', 'middle', 'secondary', 'university', 'vocational']);
});

test('each education level maps to the institution type that teaches it', () => {
    assert.equal(levelToInstitutionType('primary'), 'primary');
    assert.equal(levelToInstitutionType('middle'), 'middle');
    assert.equal(levelToInstitutionType('secondary'), 'secondary');
    assert.equal(levelToInstitutionType('vocational'), 'vocational');
    for (const level of ['licence', 'master', 'doctorate']) assert.equal(levelToInstitutionType(level), 'university');
    assert.equal(levelToInstitutionType(''), null);
    assert.equal(levelToInstitutionType('kindergarten'), null);
    assert.equal(levelToInstitutionType('toString'), null);
});

test('the select label is "Name — City", the name alone without a city', () => {
    assert.equal(institutionLabel({ name: 'Lycée A', city: 'Oran' }), 'Lycée A — Oran');
    assert.equal(institutionLabel({ name: 'CEM B', city: null }), 'CEM B');
    assert.equal(institutionLabel({ name: 'CEM B', city: '' }), 'CEM B');
});

test('institutions of the year level come first, each group by name', () => {
    const list = [
        { id: 1, name: 'Lycée B', city: 'Alger', type: 'secondary' },
        { id: 2, name: 'CEM A', city: null, type: 'middle' },
        { id: 3, name: 'Lycée A', city: 'Oran', type: 'secondary' },
        { id: 4, name: 'Annexe', city: null, type: null },
    ];

    assert.deepEqual(institutionOptions(list, 'secondary').map((o) => o.value), [3, 1, 4, 2]);
    assert.deepEqual(institutionOptions(list, '').map((o) => o.value), [4, 2, 3, 1]);
    assert.deepEqual(institutionOptions(list, 'secondary')[0], { value: 3, label: 'Lycée A — Oran', keywords: 'Oran' });
    assert.equal(institutionOptions(list, 'middle')[1].keywords, '');
});

test('a same name and city is a duplicate, whatever the case and spaces', () => {
    const list = [
        { id: 1, name: 'Lycée Ibn Khaldoun', city: 'Béjaïa' },
        { id: 2, name: 'CEM 1', city: null },
    ];

    assert.equal(findDuplicate(list, '  lycée ibn khaldoun ', 'béjaïa')?.id, 1);
    assert.equal(findDuplicate(list, 'Lycée Ibn Khaldoun', 'Alger'), null);
    assert.equal(findDuplicate(list, 'cem 1', '')?.id, 2);
    assert.equal(findDuplicate(list, 'Lycée Ibn Khaldoun', 'Béjaïa', 1), null);
    assert.equal(findDuplicate(list, '  ', ''), null);
});
