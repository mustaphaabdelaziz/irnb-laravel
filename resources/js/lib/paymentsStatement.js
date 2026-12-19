/**
 * Which subscriptions go on the payments statement (player page). Every row
 * starts ticked (owner decision 2026-12-18). When the rows change (one
 * assigned, one removed), a new row comes in ticked, a removed row drops out,
 * and the user's other ticks stay as they were.
 *
 * @param {number[]} ticked       ids ticked now
 * @param {number[]} previousIds  the rows before the change
 * @param {number[]} currentIds   the rows now
 * @returns {number[]}
 */
export function syncTicked(ticked, previousIds, currentIds) {
    const before = new Set(previousIds);
    const kept = new Set(ticked);

    return currentIds.filter((id) => kept.has(id) || !before.has(id));
}

/**
 * The ids sent to the statement: the ticked rows. The server prints them by season (year), then id.
 *
 * @param {number[]} ticked
 * @param {number[]} currentIds
 * @returns {number[]}
 */
export function statementSubs(ticked, currentIds) {
    const kept = new Set(ticked);

    return currentIds.filter((id) => kept.has(id));
}
