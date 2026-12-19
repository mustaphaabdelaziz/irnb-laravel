<script setup>
import { computed, inject, onBeforeUnmount, onMounted, ref } from 'vue';
import { Link } from '@inertiajs/vue3';
import Icon from '@/Components/Icon.vue';

/**
 * Icon-only action button whose name slides open beside the icon on hover or
 * keyboard focus. Renders a <button>, an Inertia <Link> (href) or a plain <a>
 * (href + external). The label doubles as aria-label/title, so touch and
 * screen-reader users still get the name. Form submits (Save/Cancel/Confirm)
 * keep text buttons — this is for actions only.
 */
const props = defineProps({
    icon: { type: String, required: true },
    label: { type: String, required: true },
    variant: { type: String, default: 'neutral' }, // neutral | primary | danger | success | ghost
    size: { type: String, default: 'md' }, // sm | md
    href: { type: String, default: null },
    external: { type: Boolean, default: false }, // plain <a>: downloads, prints, new tabs
    method: { type: String, default: null },
    as: { type: String, default: null },
    type: { type: String, default: 'button' },
    pressed: { type: Boolean, default: null }, // toggle buttons (view switchers)
    plain: { type: Boolean, default: false }, // no ring/background — dense rows (table actions)
    iconClass: { type: String, default: '' }, // extra classes for the icon only (e.g. rtl:rotate-180 for directional arrows)
    iconOnly: { type: Boolean, default: false }, // never slide the name open; the title tooltip still names it
});

// Inside an action sheet (PageActions on a phone) the button is a full-width
// row: icon + full name, 44 px tall, no ring. A click also closes the sheet —
// on the next tick, so links still follow their href first.
const sheet = inject('sheetScope', null);
const asRow = computed(() => sheet?.kind === 'action');
function onRowClick() {
    if (asRow.value) setTimeout(() => sheet.done(), 0);
}
const BASE = 'group/ib inline-flex shrink-0 items-center justify-center whitespace-nowrap rounded-lg font-medium transition-colors duration-150 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 focus-visible:ring-offset-1 disabled:pointer-events-none disabled:cursor-not-allowed disabled:grayscale disabled:opacity-50 dark:focus-visible:ring-offset-slate-900';
const ROW = 'flex min-h-11 w-full items-center gap-3 rounded-lg px-3 text-start text-sm font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 disabled:pointer-events-none disabled:opacity-50';

const tag = computed(() => {
    if (props.href) return props.external ? 'a' : Link;
    return 'button';
});

const VARIANTS = {
    neutral: 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 hover:text-slate-900 dark:bg-slate-900 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800 dark:hover:text-white',
    primary: 'bg-primary-600 text-white shadow-sm hover:bg-primary-700',
    danger: 'bg-white text-rose-600 ring-1 ring-rose-200 hover:bg-rose-50 hover:text-rose-700 dark:bg-slate-900 dark:text-rose-300 dark:ring-rose-900/60 dark:hover:bg-rose-900/30 dark:hover:text-rose-300',
    success: 'bg-white text-emerald-600 ring-1 ring-emerald-200 hover:bg-emerald-50 hover:text-emerald-700 dark:bg-slate-900 dark:text-emerald-300 dark:ring-emerald-900/60 dark:hover:bg-emerald-900/30 dark:hover:text-emerald-300',
    ghost: 'text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-white',
};

const PLAIN = {
    neutral: 'text-slate-500 hover:bg-slate-100 hover:text-slate-900 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-white',
    primary: 'text-primary-600 hover:bg-primary-50 hover:text-primary-800 dark:text-primary-300 dark:hover:bg-primary-500/10 dark:hover:text-primary-200',
    danger: 'text-rose-500 hover:bg-rose-50 hover:text-rose-700 dark:text-rose-400 dark:hover:bg-rose-900/30 dark:hover:text-rose-300',
    success: 'text-emerald-600 hover:bg-emerald-50 hover:text-emerald-800 dark:text-emerald-400 dark:hover:bg-emerald-900/30 dark:hover:text-emerald-200',
    ghost: VARIANTS.ghost,
};

const colorClass = computed(() => {
    const map = props.plain ? PLAIN : VARIANTS;
    return map[props.variant] ?? map.neutral;
});

// sm grows to a 36 px target on touch screens: 28 px is too small for a finger.
const SIZES = {
    sm: 'h-7 min-w-7 px-1.5 text-xs [@media(pointer:coarse)]:h-9 [@media(pointer:coarse)]:min-w-9',
    md: 'h-9 min-w-9 px-2.5 text-sm',
};

// Opening the name makes the button wider, and that can move the layout under
// the pointer: in a table the actions column widens and every column reflows;
// in a tight row the row wraps. The button jumps, the hover ends, the layout
// snaps back, and it loops — a jitter. So the name only opens where it is safe:
//   - never inside a table cell (the column would resize on every hover),
//   - never on touch screens (a tap leaves a sticky hover that opens it),
//   - and if the button still moves while opening (its top shifts, or both of
//     its edges shift = the row reflowed), it stays icon-only from then on.
// The title still names the button everywhere.
const root = ref(null);
const locked = ref(false);
let probe = null;

function nodeOf() {
    const node = root.value?.$el ?? root.value;
    return node?.getBoundingClientRect ? node : null;
}

onMounted(() => {
    if (props.iconOnly || asRow.value) return;
    const node = nodeOf();
    if (node?.closest?.('td, th, [role="cell"], [role="gridcell"]')) {
        locked.value = true;
        return;
    }
    const fine = typeof window !== 'undefined' && window.matchMedia
        ? window.matchMedia('(hover: hover) and (pointer: fine)').matches
        : true;
    if (!fine) locked.value = true;
});

function onEnter() {
    if (asRow.value || props.iconOnly || locked.value) return;
    const node = nodeOf();
    if (!node) return;
    const start = node.getBoundingClientRect();
    clearTimeout(probe);
    // Sample through the 200 ms opening: the wrap can land mid-transition.
    let checks = 0;
    const check = () => {
        const now = node.getBoundingClientRect();
        const wrapped = Math.abs(now.top - start.top) > 2;
        // Growing in place keeps one edge still; both edges moving means the
        // row around the button reflowed.
        const reflowed = Math.abs(now.left - start.left) > 2 && Math.abs(now.right - start.right) > 2;
        if (wrapped || reflowed) {
            locked.value = true;
            return;
        }
        if (++checks < 6) probe = setTimeout(check, 50);
    };
    probe = setTimeout(check, 30);
}

onBeforeUnmount(() => clearTimeout(probe));

const pressedClass ='bg-white text-slate-900 shadow-sm ring-1 ring-slate-200 dark:bg-slate-700 dark:text-white dark:ring-slate-600';
</script>

<template>
    <component
        :is="tag"
        ref="root"
        :href="href || undefined"
        :method="!external && href ? method || undefined : undefined"
        :as="!external && href ? as || undefined : undefined"
        :type="href ? undefined : type"
        :aria-label="label"
        :title="label"
        :aria-pressed="pressed === null ? undefined : pressed"
        :class="asRow ? [ROW, PLAIN[variant] ?? PLAIN.neutral] : [BASE, SIZES[size] ?? SIZES.md, pressed ? pressedClass : colorClass]"
        @click="onRowClick"
        @mouseenter="onEnter"
    >
        <Icon :name="icon" class="text-[1.1em]" :class="iconClass" />
        <span v-if="asRow" class="min-w-0 truncate">{{ label }}</span>
        <span
            v-else-if="!iconOnly && !locked"
            class="grid grid-cols-[0fr] opacity-0 transition-all duration-200 ease-out group-hover/ib:grid-cols-[1fr] group-hover/ib:opacity-100 group-focus-visible/ib:grid-cols-[1fr] group-focus-visible/ib:opacity-100 motion-reduce:transition-none"
            aria-hidden="true"
        >
            <span class="overflow-hidden ps-0 transition-[padding] duration-200 group-hover/ib:ps-1.5 group-focus-visible/ib:ps-1.5">{{ label }}</span>
        </span>
        <slot />
    </component>
</template>
