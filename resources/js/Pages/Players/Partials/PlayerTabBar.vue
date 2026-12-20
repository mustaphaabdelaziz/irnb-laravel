<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { nextTabIndex } from '@/lib/playerTabs';

// The player page's tab bar (spec 2026-12-20 §2): WAI-ARIA tabs with badges.
// Below xl it sticks under the app's top bar and scrolls sideways, with a fade
// on the edge where more tabs hide; at xl it sits still above the content.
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

function measure() {
    const el = list.value;
    if (!el) return;
    more.value = el.scrollWidth - el.clientWidth - Math.abs(el.scrollLeft) > 4;
}

function buttons() {
    return list.value ? [...list.value.querySelectorAll('[role="tab"]')] : [];
}

async function select(key, focus = false) {
    if (key !== props.modelValue) emit('update:modelValue', key);
    await nextTick();
    const button = buttons().find((b) => b.dataset.key === key);
    button?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    if (focus) button?.focus();
}

function onKey(event) {
    const index = props.tabs.findIndex((tab) => tab.key === props.modelValue);
    const rtl = document.documentElement.dir === 'rtl';
    const next = nextTabIndex(index, event.key, props.tabs.length, rtl);
    if (next === null) return;
    event.preventDefault();
    select(props.tabs[next].key, true);
}

// Stick right under the app's top bar, whatever its height (spec 2026-12-20 §2): it is
// 64 px on wide screens but two rows (about 85 px) on a phone, and it stops sticking
// once taller than 96 px (AppShell), when the tab bar goes to the very top. null = the
// class's top-16.
const stickTop = ref(null);
let topBarObserver = null;
function measureTop() {
    // Next frame: AppShell switches the bar between sticky and relative in its own observer.
    requestAnimationFrame(() => {
        const topBar = document.querySelector('[data-app-top-bar]');
        stickTop.value = topBar ? (getComputedStyle(topBar).position === 'sticky' ? topBar.offsetHeight : 0) : null;
    });
}

watch(() => props.modelValue, () => nextTick(measure));
watch(() => props.tabs, () => nextTick(measure), { deep: true });
onMounted(() => {
    measure();
    window.addEventListener('resize', measure);
    const topBar = document.querySelector('[data-app-top-bar]');
    if (topBar && typeof ResizeObserver !== 'undefined') {
        topBarObserver = new ResizeObserver(measureTop);
        topBarObserver.observe(topBar);
    }
    measureTop();
});
onBeforeUnmount(() => {
    window.removeEventListener('resize', measure);
    topBarObserver?.disconnect();
});
</script>

<template>
    <div data-help="player-tabs-bar" :style="stickTop === null ? null : { top: `${stickTop}px` }" class="sticky top-16 z-20 rounded-2xl bg-white/95 p-1 shadow-sm ring-1 ring-slate-200 backdrop-blur dark:bg-slate-900/95 dark:ring-slate-800 xl:static">
        <div class="relative">
            <div ref="list" role="tablist" :aria-label="label" class="flex gap-1 overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden" @keydown="onKey" @scroll.passive="measure">
                <button
                    v-for="tab in tabs"
                    :id="`player-tab-${tab.key}`"
                    :key="tab.key"
                    type="button"
                    role="tab"
                    :data-key="tab.key"
                    :data-help="`player-tab-${tab.key}`"
                    :aria-selected="tab.key === modelValue ? 'true' : 'false'"
                    :aria-controls="`player-panel-${tab.key}`"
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
            <!-- More tabs hidden at the end side (left in Arabic): a fade says "scroll". -->
            <div v-if="more" aria-hidden="true" class="pointer-events-none absolute inset-y-0 end-0 w-8 from-white dark:from-slate-900 ltr:bg-gradient-to-l rtl:bg-gradient-to-r" />
        </div>
    </div>
</template>
