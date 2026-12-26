import { categoriesForBranch } from './categoryPicker.js';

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

/**
 * The branch a tag picker works with: the chosen one, or the only branch of a
 * single-branch club (whose select is hidden). The stored value is untouched.
 */
export function tagBranch(branches, branchId) {
    if (branchId != null) return branchId;
    return (branches ?? []).length === 1 ? branches[0].id : null;
}

/**
 * Does a category still fit a branch? Its own categories only (active ones of
 * that branch, plus owner-less ones): no keep list, so a category of another
 * branch does not fit.
 */
export function categoryFits(categories, branchId, categoryId) {
    if (categoryId == null) return true;

    return categoriesForBranch(categories, branchId).some((c) => Number(c.id) === Number(categoryId));
}

/**
 * Should changing the branch clear the category? Only when the category fitted
 * the old branch and no longer fits the new one. A category that never fitted
 * (an inactive one stored on the record, arriving together with its branch)
 * is the record's own value, not something the user's pick orphaned.
 */
export function categoryOrphaned(categories, oldBranchId, newBranchId, categoryId) {
    return categoryFits(categories, oldBranchId, categoryId) && !categoryFits(categories, newBranchId, categoryId);
}
