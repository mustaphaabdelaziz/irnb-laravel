<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { nextTabIndex } from '@/lib/playerTabs';

// The player page's tab bar (spec 2026-12-20 §2): WAI-ARIA tabs with badges.
// Below xl it sticks under the app's top bar (AppShell publishes its height as --app-top-bar-h, 0 once the bar scrolls away); at xl it sits still above the content.
// From sm up the tabs wrap onto more rows, so a mouse reaches every tab (the scrollbar is hidden, and at xl the workspace column is narrow);
// on phones (below sm) they scroll sideways under the finger, with a fade on the edge where more tabs hide (spec 2026-12-20).
const props = defineProps({
    tabs: { type: Array, required: true }, // [{ key, label, badge?: { text, tone } }]
    modelValue: { type: String, required: true },
    label: { type: String, required: true },
});
const emit = defineEmits(['update:modelValue']);

const list = ref(null);
const hasActive = computed(() => props.tabs.some((tab) => tab.key === props.modelValue));
const more = ref(false);
const TONE = {
    red: 'bg-rose-50 text-rose-700 dark:bg-rose-500/10 dark:text-rose-300',
    amber: 'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-300',
    green: 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300',
    slate: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
};

// The fade shows only while tabs really hide past the end edge: never when the tabs wrap or all fit (spec 2026-12-20).
function measure() {
    const el = list.value;
    if (!el) return;
    const overflow = el.scrollWidth - el.clientWidth;
    more.value = overflow > 4 && overflow - Math.abs(el.scrollLeft) > 4;
}

let observer = null;

function buttons() {
    return list.value ? [...list.value.querySelectorAll('[role="tab"]')] : [];
}

// Below sm the list scrolls sideways: bring the active tab into view by moving
// the list's scrollLeft only. scrollIntoView could also scroll the page
// vertically (spec 2026-12-20). In RTL, Chrome's scrollLeft runs from 0 down to
// negative values; working from the button's offset to the list's edges keeps
// both directions right. From sm up the tabs wrap and nothing scrolls.
function revealActive() {
    const el = list.value;
    if (!el || el.scrollWidth <= el.clientWidth) return;
    const button = buttons().find((b) => b.dataset.key === props.modelValue);
    if (!button) return;
    const box = el.getBoundingClientRect();
    const tab = button.getBoundingClientRect();
    const pad = 8;
    if (tab.left < box.left + pad) el.scrollLeft -= box.left + pad - tab.left;
    else if (tab.right > box.right - pad) el.scrollLeft += tab.right - (box.right - pad);
}

async function select(key, focus = false) {
    if (key !== props.modelValue) emit('update:modelValue', key);
    await nextTick();
    revealActive();
    if (focus) buttons().find((b) => b.dataset.key === key)?.focus({ preventScroll: true });
}

function onKey(event) {
    const index = props.tabs.findIndex((tab) => tab.key === props.modelValue);
    const rtl = document.documentElement.dir === 'rtl';
    const next = nextTabIndex(index, event.key, props.tabs.length, rtl);
    if (next === null) return;
    event.preventDefault();
    select(props.tabs[next].key, true);
}

watch(() => props.modelValue, () => nextTick(() => {
    revealActive();
    measure();
}));
watch(() => props.tabs, () => nextTick(measure), { deep: true });
onMounted(() => {
    revealActive();
    measure();
    window.addEventListener('resize', measure);
    // Labels change width when the web font arrives or a badge appears: measure again then too.
    if (typeof ResizeObserver !== 'undefined' && list.value) {
        observer = new ResizeObserver(measure);
        observer.observe(list.value);
    }
});
onBeforeUnmount(() => {
    window.removeEventListener('resize', measure);
    observer?.disconnect();
});
</script>

<template>
    <div data-help="player-tabs-bar" class="sticky top-[var(--app-top-bar-h,4rem)] z-20 rounded-2xl bg-white/95 p-1 shadow-sm ring-1 ring-slate-200 backdrop-blur dark:bg-slate-900/95 dark:ring-slate-800 xl:static">
        <div class="relative">
            <div ref="list" role="tablist" :aria-label="label" class="flex gap-1 overflow-x-auto [scrollbar-width:none] sm:flex-wrap sm:overflow-x-visible [&::-webkit-scrollbar]:hidden" @keydown="onKey" @scroll.passive="measure">
                <button
                    v-for="tab in tabs"
                    :id="`player-tab-${tab.key}`"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-key="tab.key"
                    :data-help="`player-tab-${tab.key}`"
                    :aria-selected="tab.key === modelValue ? 'true' : 'false'"
                    :aria-controls="tab.key === modelValue ? `player-panel-${tab.key}` : undefined"
                    :tabindex="tab.key === (hasActive ? modelValue : tabs[0]?.key) ? 0 : -1"
                    class="inline-flex min-h-10 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-xl px-3 text-sm transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500"
                    :class="tab.key === modelValue
                        ? 'bg-primary-50 font-semibold text-primary-700 dark:bg-primary-500/10 dark:text-primary-300'
                        : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800'"
                    @click="select(tab.key)"
                >
                    {{ tab.label }}
                    <span v-if="tab.badge" class="rounded-full px-1.5 text-[11px] font-semibold tabular-nums" :class="TONE[tab.badge.tone] ?? TONE.slate">{{ tab.badge.text }}</span>
                </button>
            </div>
            <!-- Phones only: more tabs hidden at the end side (left in Arabic), a fade says "swipe". From sm the tabs wrap, nothing hides. -->
            <div v-if="more" aria-hidden="true" class="pointer-events-none absolute inset-y-0 end-0 w-8 from-white dark:from-slate-900 ltr:bg-gradient-to-l rtl:bg-gradient-to-r sm:hidden" />
        </div>
    </div>
</template>
