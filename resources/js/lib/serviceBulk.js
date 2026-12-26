/**
 * Bulk trip entry helpers (services P2). The server builds the preview rows;
 * these turn them into editable items and back into what the save sends.
 */

/** ISO weekday of a 'Y-m-d' date: 1 = Monday … 7 = Sunday (read in UTC, so no timezone shift). */
export function isoWeekday(date) {
    const day = new Date(`${date}T00:00:00Z`).getUTCDay();

    return day === 0 ? 7 : day;
}

/**
 * Preview rows → editable items. A row is ticked unless already logged. A row
 * that comes back after a reload keeps its edits (tick, note, price, tags),
 * unless it is now logged.
 */
export function toItems(rows, previous = []) {
    const before = new Map((previous ?? []).map((item) => [item.key, item]));

    return (rows ?? []).map((row) => {
        const fresh = { ...row, ticked: !row.logged, note: '', price: row.price ?? '' };
        const kept = before.get(row.key);
        if (!kept || row.logged) return fresh;

        return {
            ...fresh,
            ticked: kept.ticked,
            note: kept.note,
            price: kept.price,
            branch_id: kept.branch_id,
            category_id: kept.category_id,
            group_id: kept.group_id,
        };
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
