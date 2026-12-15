import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

const isEmpty = (v) => v === '' || v === null || v === undefined || v === false
    || (Array.isArray(v) && v.length === 0);

/**
 * A multi-select filter's value as a list of strings, from whatever the
 * server echoed or localStorage held: a list, an old single value, or nothing.
 *
 * @param {unknown} value
 * @returns {string[]}
 */
export function asList(value) {
    const list = Array.isArray(value) ? value : [value];
    return [...new Set(list
        .filter((v) => typeof v === 'string' || typeof v === 'number')
        .map((v) => String(v).trim())
        .filter((v) => v !== ''))];
}

/**
 * Server-side list filtering without a full page visit.
 *
 * Each filter change reloads only the props that depend on the filters, keeps
 * the scroll position and component state (open modals, focused search box),
 * replaces the history entry instead of stacking one per keystroke, and swaps
 * the global progress bar for a local `loading` flag. Filters stay in the
 * query string so a filtered view survives a refresh and can be bookmarked
 * or shared.
 *
 * A filter value may be a list (multi-select): Inertia sends it as
 * `key[]=a&key[]=b` and an empty list counts as no filter.
 *
 * Inertia interrupts a still-running visit when a new one starts, so a slow
 * response can never overwrite the results of a newer query.
 *
 * With `quick`, a change of only the `quick.params` (the search box) reloads
 * only `quick.only` (the rows), so each keystroke stays light; the rest of
 * `only` (charts, totals) follows once the typing has paused `quick.settle` ms
 * after the rows arrived. Any other change reloads everything at once.
 *
 * @param {string} routeName  the index route to reload
 * @param {() => Record<string, unknown>} getParams  current filter values; empty ones are dropped
 * @param {{ only?: string[], quick?: { params: string[], only: string[], settle?: number } }} [options]
 *        props that change with the filters
 */
export function useListFilters(routeName, getParams, { only = [], quick = null } = {}) {
    const loading = ref(false);

    const params = computed(() => Object.fromEntries(
        Object.entries(getParams()).filter(([, v]) => !isEmpty(v)),
    ));

    // `loading` only turns on for a reload that is actually slow: a fast one
    // would otherwise dim and restore the list on every keystroke, which reads
    // as the page reloading.
    let slow = null;
    // The deferred reload of what a quick reload left out.
    let settle = null;

    function visit(props, { track = true, onSuccess } = {}) {
        router.get(route(routeName), params.value, {
            only: props,
            preserveState: true,
            preserveScroll: true,
            replace: true,
            showProgress: false,
            onStart: () => {
                if (!track) return;
                clearTimeout(slow);
                slow = setTimeout(() => { loading.value = true; }, 400);
            },
            onSuccess,
            onFinish: () => {
                if (!track) return;
                clearTimeout(slow);
                loading.value = false;
            },
        });
    }

    function apply(now, before) {
        clearTimeout(settle);
        if (quick && before !== undefined && onlyQuickChanged(JSON.parse(now), JSON.parse(before), quick.params)) {
            const rest = only.filter((prop) => !quick.only.includes(prop));
            visit(quick.only, {
                onSuccess: () => {
                    if (rest.length) settle = setTimeout(() => visit(rest, { track: false }), quick.settle ?? 800);
                },
            });
            return;
        }
        visit(only);
    }

    // `params` is a fresh object whenever any source ref changes; compare the
    // serialized query so e.g. '' -> undefined doesn't fire a request.
    watch(() => JSON.stringify(params.value), apply);

    // A pending chart reload must not fire after the page is gone.
    onBeforeUnmount(() => clearTimeout(settle));

    return { params, loading };
}

/**
 * Only keys of `keys` differ between two param sets.
 *
 * @param {Record<string, unknown>} now
 * @param {Record<string, unknown>} before
 * @param {string[]} keys
 */
export function onlyQuickChanged(now, before, keys) {
    const changed = [...new Set([...Object.keys(now), ...Object.keys(before)])]
        .filter((key) => JSON.stringify(now[key]) !== JSON.stringify(before[key]));
    return changed.length > 0 && changed.every((key) => keys.includes(key));
}
