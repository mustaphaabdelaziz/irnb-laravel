// Pure helpers for a category's age band (spec 2026-12-18). Age = season start
// year − birth year, so a band maps to birth years that move every season.
// No Vue and no `@/` imports, so `node --test` can load this file directly.

const blank = (v) => v === null || v === undefined || v === '';

// Left-to-right isolate (LRI … PDI): keeps "17–18" in that order inside Arabic
// text, where the dash between two numbers would otherwise flip them.
const ltr = (s) => `⁦${s}⁩`;

export function bandLabel(min, max) {
    if (blank(min) && blank(max)) return '—';
    if (blank(max)) return ltr(`${min}+`);
    if (blank(min)) return ltr(`≤ ${max}`);
    return ltr(Number(min) === Number(max) ? `${min}` : `${min}–${max}`);
}

/** Birth years the band covers in that season; null when the category has no rule. */
export function bornYears(min, max, seasonStartYear) {
    if (blank(min) && blank(max)) return null;
    return {
        from: blank(max) ? null : seasonStartYear - Number(max),
        to: blank(min) ? null : seasonStartYear - Number(min),
    };
}
