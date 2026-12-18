// Shared rules of the institutions list and the academic-form picker.
// INSTITUTION_TYPES mirrors App\Models\Institution::TYPES.

export const INSTITUTION_TYPES = ['primary', 'middle', 'secondary', 'university', 'vocational'];

// Education level of a school year → the institution type that teaches it.
const LEVEL_TYPE = {
    primary: 'primary',
    middle: 'middle',
    secondary: 'secondary',
    vocational: 'vocational',
    licence: 'university',
    master: 'university',
    doctorate: 'university',
};

export const levelToInstitutionType = (level) => (Object.hasOwn(LEVEL_TYPE, level) ? LEVEL_TYPE[level] : null);

// Picker label: "Name — City" (the rest of the app prints "Name (City)").
export const institutionLabel = (institution) => (institution?.city
    ? `${institution.name} — ${institution.city}`
    : (institution?.name ?? ''));

// SearchableSelect options: the year level's institutions first, each group by name.
export function institutionOptions(list, level) {
    const wanted = levelToInstitutionType(level);
    const group = (institution) => (wanted !== null && institution.type === wanted ? 0 : 1);

    return [...list]
        .sort((a, b) => group(a) - group(b) || String(a.name).localeCompare(String(b.name)))
        .map((institution) => ({
            value: institution.id,
            label: institutionLabel(institution),
            keywords: institution.city ?? '',
        }));
}

const norm = (text) => String(text ?? '').trim().toLowerCase();

// Same name and city as another institution: the form warns, it does not block.
export function findDuplicate(list, name, city, ignoreId = null) {
    const key = norm(name);
    if (key === '') return null;

    return list.find((institution) => institution.id !== ignoreId
        && norm(institution.name) === key
        && norm(institution.city) === norm(city)) ?? null;
}
