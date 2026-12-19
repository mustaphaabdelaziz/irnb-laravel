// Pure helpers of the "Club owes the player" card (tests/js/changeOwed.test.mjs).

/** Money rounded to cents; anything not a number is 0. */
export const round2 = (value) => Math.round((Number(value) || 0) * 100) / 100;

/**
 * The player's obligations that still owe something, in the debt order:
 * oldest season first, then the order they were added.
 */
export function openObligations(subs) {
    return (subs ?? [])
        .filter((s) => round2(s.remaining_amount) > 0)
        .slice()
        .sort((a, b) => ((a.year ?? 0) - (b.year ?? 0)) || (a.id - b.id))
        .map((s) => ({
            id: s.id,
            due: round2(s.remaining_amount),
            name: s.subscription?.name || s.label || null,
            year: s.subscription ? (s.subscription.year_label || null) : s.year,
        }));
}

/** The most the change can pay: what it holds, and no more than the ticked lines owe. */
export function applyCap(changeTotal, picked) {
    const due = round2((picked ?? []).reduce((sum, o) => sum + (Number(o.due) || 0), 0));

    return Math.min(round2(changeTotal), due);
}
