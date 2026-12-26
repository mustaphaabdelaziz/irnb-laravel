/**
 * A service's or a trip's tags as text: "Natation · U12 · Groupe A".
 * Unknown or empty ids are skipped.
 */
export function tagText(item, lookups, separator = ' · ') {
    const name = (list, id) => (id == null ? null : (list ?? []).find((entry) => Number(entry.id) === Number(id))?.name ?? null);

    return [
        name(lookups.branches, item?.branch_id),
        name(lookups.categories, item?.category_id),
        name(lookups.groups, item?.group_id),
    ].filter(Boolean).join(separator);
}
