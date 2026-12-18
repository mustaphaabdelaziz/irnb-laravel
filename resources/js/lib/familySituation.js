// Parents status of a player (owner 2026-12-18). Stored on the player as
// father_status / mother_status (alive | deceased) and parents_status
// (married | divorced | separated); null or '' = not filled in.

export const PARENT_STATES = ['alive', 'deceased'];
export const PARENTS_STATES = ['married', 'divorced', 'separated'];
// The players-list filter values, as PlayerController::applyPlayerFilters reads them.
export const FAMILY_FILTERS = ['orphan_father', 'orphan_mother', 'orphan', 'parents_apart'];

// Arabic and French agree the word with the parent (متوفى / متوفاة,
// décédé / décédée), so the father and the mother have their own keys.
const FATHER_KEYS = { alive: 'family.father.alive', deceased: 'family.father.deceased' };
const MOTHER_KEYS = { alive: 'family.mother.alive', deceased: 'family.mother.deceased' };
const PARENTS_KEYS = {
    married: 'family.parents.married',
    divorced: 'family.parents.divorced',
    separated: 'family.parents.separated',
};
const FILTER_KEYS = {
    orphan_father: 'family.filter_orphan_father',
    orphan_mother: 'family.filter_orphan_mother',
    orphan: 'family.filter_orphan',
    parents_apart: 'family.filter_parents_apart',
};

export const FAMILY_I18N_KEYS = [
    'family.title', 'family.father_status', 'family.mother_status', 'family.parents_status',
    ...Object.values(FATHER_KEYS), ...Object.values(MOTHER_KEYS), ...Object.values(PARENTS_KEYS),
    'family.orphan', 'family.orphan_female', 'family.empty', 'family.fill',
    'family.filter_all', ...Object.values(FILTER_KEYS),
];

// Own keys only: a stray value such as "constructor" must not find Object's.
const keyIn = (map, value) => (typeof value === 'string' && Object.hasOwn(map, value) ? map[value] : null);

export const fatherStatusKey = (value) => keyIn(FATHER_KEYS, value);
export const motherStatusKey = (value) => keyIn(MOTHER_KEYS, value);
export const parentsStatusKey = (value) => keyIn(PARENTS_KEYS, value);
export const familyFilterKey = (value) => keyIn(FILTER_KEYS, value);

/** The label key of a merge-page value, for the three family columns only. */
export function familyValueKey(field, value) {
    if (field === 'father_status') return fatherStatusKey(value);
    if (field === 'mother_status') return motherStatusKey(value);
    if (field === 'parents_status') return parentsStatusKey(value);
    return null;
}

/** Orphan (يتيم): either parent deceased. */
export function isOrphan(player) {
    return player?.father_status === 'deceased' || player?.mother_status === 'deceased';
}

export function hasFamilySituation(player) {
    return Boolean(player?.father_status || player?.mother_status || player?.parents_status);
}

/** «يتيم» or «يتيمة»: the badge agrees with the player's gender. */
export function orphanKey(player) {
    return player?.gender === 'Female' ? 'family.orphan_female' : 'family.orphan';
}
