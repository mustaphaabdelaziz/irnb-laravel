// Pure helpers for the handout pages (no Vue, no `@/`), so node --test loads them.

export const HANDOUT_STATES = ['not_taken', 'partial', 'taken'];

const COLORS = { taken: 'emerald', partial: 'amber', not_taken: 'slate' };

/** Badge colour of a row state. */
export function stateColor(state) {
    return COLORS[state] ?? 'slate';
}

/** The ticked piece ids with `id` flipped, sorted. */
export function togglePiece(ids, id) {
    const set = new Set(ids);
    if (set.has(id)) set.delete(id); else set.add(id);
    return [...set].sort((a, b) => a - b);
}

/** What a row save sends (handouts.players.update / players.handouts.update). */
export function rowPayload(row, overrides = {}) {
    return {
        piece_ids: row.piece_ids ?? [],
        taken_at: row.taken_at ?? null,
        size: row.size ?? null,
        shirt_number: row.shirt_number ?? null,
        note: row.note ?? null,
        ...overrides,
    };
}
