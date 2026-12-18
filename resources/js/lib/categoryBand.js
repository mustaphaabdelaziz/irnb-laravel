// Pure helpers for a category's age band (spec 2026-12-18). Age = season start
// year − birth year, so a band maps to birth years that move every season.
// No Vue and no `@/` imports, so `node --test` can load this file directly.

const blank = (v) => v === null || v === undefined || v === '';

export function bandLabel(min, max) {
    if (blank(min) && blank(max)) return '—';
    if (blank(max)) return `${min}+`;
    if (blank(min)) return `≤ ${max}`;
    return Number(min) === Number(max) ? `${min}` : `${min}–${max}`;
}

/** Birth years the band covers in that season; null when the category has no rule. */
export function bornYears(min, max, seasonStartYear) {
    if (blank(min) && blank(max)) return null;
    return {
        from: blank(max) ? null : seasonStartYear - Number(max),
        to: blank(min) ? null : seasonStartYear - Number(min),
    };
}
