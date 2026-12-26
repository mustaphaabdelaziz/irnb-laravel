/**
 * Bulk trip entry helpers (services P2). The server builds the preview rows;
 * these turn them into editable items and back into what the save sends.
 */

/** ISO weekday of a 'Y-m-d' date: 1 = Monday … 7 = Sunday (read in UTC, so no timezone shift). */
export function isoWeekday(date) {
    const day = new Date(`${date}T00:00:00Z`).getUTCDay();

    return day === 0 ? 7 : day;
}

const TAGS = ['branch_id', 'category_id', 'group_id'];

/**
 * Preview rows → editable items. A row is ticked unless already logged. A row
 * that comes back after a reload keeps what the user edited (tick, note, price,
 * and each tag they changed), unless it is now logged. A tag the user did not
 * touch takes the new server value, so a changed scope never keeps a stale tag.
 * `origin` remembers the tags the server sent, to tell an edit from a leftover.
 * At most `maxTicked` rows start ticked (the save takes no more), first ones first.
 */
export function toItems(rows, previous = [], maxTicked = Infinity) {
    const before = new Map((previous ?? []).map((item) => [item.key, item]));
    let preTicked = 0;

    return (rows ?? []).map((row) => {
        const origin = Object.fromEntries(TAGS.map((tag) => [tag, row[tag] ?? null]));
        const fresh = { ...row, origin, ticked: !row.logged, note: '', price: row.price ?? '' };
        const kept = before.get(row.key);
        if (!kept || row.logged) {
            if (fresh.ticked && ++preTicked > maxTicked) fresh.ticked = false;

            return fresh;
        }
        if (kept.ticked) preTicked++;

        const edited = Object.fromEntries(TAGS
            .filter((tag) => (kept[tag] ?? null) !== (kept.origin?.[tag] ?? null))
            .map((tag) => [tag, kept[tag] ?? null]));

        return { ...fresh, ticked: kept.ticked, note: kept.note, price: kept.price, ...edited };
    });
}

/** What the save sends: ticked rows not yet logged, in order; the price only for Finance → view. */
export function bulkPayload(items, canSeeMoney) {
    return (items ?? [])
        .filter((item) => item.ticked && !item.logged)
        .map((item) => ({
            linked_type: item.linked_type ?? null,
            linked_id: item.linked_type ? item.linked_id : null,
            date: item.date,
            branch_id: item.branch_id ?? null,
            category_id: item.category_id ?? null,
            group_id: item.group_id ?? null,
            note: item.note ? item.note : null,
            ...(canSeeMoney ? { price: item.price } : {}),
        }));
}
