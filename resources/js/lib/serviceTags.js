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

// A service lists several branches, categories and groups (2026-12-26); a trip keeps one of each.

/**
 * A service's lists as text: "Natation, Football · Juniors, Seniors · Groupe 1, Groupe 2".
 * Unknown ids and empty lists are skipped.
 */
export function serviceTagText(service, lookups, separator = ' · ', listSeparator = ', ') {
    const names = (list, ids) => (ids ?? [])
        .map((id) => (list ?? []).find((entry) => Number(entry.id) === Number(id))?.name)
        .filter(Boolean)
        .join(listSeparator);

    return [
        names(lookups.branches, service?.branch_ids),
        names(lookups.categories, service?.category_ids),
        names(lookups.groups, service?.group_ids),
    ].filter(Boolean).join(separator);
}

/** A service list's id when it holds exactly one, else null. */
export function prefill(list) {
    return Array.isArray(list) && list.length === 1 ? list[0] : null;
}

/**
 * What a new trip takes from a service, coherent so the pickers show every tag
 * (mirrors Service::prefillTags() in PHP):
 * - group: the only listed group;
 * - category: the only listed category, else the group's;
 * - branch: the only listed branch, else the category's, else the group's;
 * - a category of another branch is dropped (with the group), and so is a
 *   group of another category or branch. An owner-less category fits any branch.
 * lookups: { categories: [{ id, branch_id }], groups: [{ id, branch_id, category_id }] }.
 */
export function prefillTags(service, lookups) {
    const find = (list, id) => (id == null ? null : (list ?? []).find((entry) => Number(entry.id) === Number(id)) ?? null);
    let group = find(lookups.groups, prefill(service?.group_ids));
    let category = find(lookups.categories, prefill(service?.category_ids) ?? group?.category_id);
    const branchId = prefill(service?.branch_ids) ?? category?.branch_id ?? group?.branch_id ?? null;

    if (category && branchId != null && category.branch_id != null && Number(category.branch_id) !== Number(branchId)) {
        category = null;
    }
    if (group && (Number(group.category_id) !== Number(category?.id)
        || (branchId != null && Number(group.branch_id) !== Number(branchId)))) {
        group = null;
    }

    return { branch_id: branchId, category_id: category?.id ?? null, group_id: group?.id ?? null };
}

/**
 * The options a trip picker offers: those of the service's list (all when the
 * list is empty), plus the value already stored, so it stays visible.
 */
export function limitOptions(options, ids, current = null) {
    if (!ids?.length) return options;
    const allowed = new Set(ids.map(Number));

    return options.filter((o) => allowed.has(Number(o.id)) || (current != null && Number(o.id) === Number(current)));
}

/**
 * The groups the service form offers: those of the ticked categories (none
 * without a category), limited to the ticked branches when some are ticked;
 * club-wide groups (no branch) always fit.
 */
export function groupsForLists(groups, branchIds, categoryIds) {
    const categories = new Set((categoryIds ?? []).map(Number));
    const branches = new Set((branchIds ?? []).map(Number));
    if (!categories.size) return [];

    return (groups ?? []).filter((g) => categories.has(Number(g.category_id))
        && (g.branch_id == null || !branches.size || branches.has(Number(g.branch_id))));
}

/**
 * The ticks left after a branch or category is unticked: one goes only when it
 * fitted before and no longer fits. A stored one that never fitted (e.g. an
 * inactive category) is the record's own value and stays.
 */
export function keptTicks(ticked, fittedBefore, fitsNow) {
    return (ticked ?? []).filter((id) => !fittedBefore(id) || fitsNow(id));
}
