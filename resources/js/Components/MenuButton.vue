<script setup>
import { computed, inject, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import Icon from '@/Components/Icon.vue';
import IconButton from '@/Components/IconButton.vue';

/**
 * One toolbar button that opens a menu of related actions (e.g. every printout
 * of a page), so the bar keeps a single icon instead of one per action.
 *
 * Items: { key, label, icon, hint?, href?, target?, onClick?, disabled?,
 *          disabledHint?, help?, danger?, formats?: [{ key, label, href, target?, download? }] }
 * - href items are plain links (prints open a new tab, files download);
 * - onClick items run code (e.g. open a dialog first: end the label with "…");
 * - disabled items stay listed, greyed, with disabledHint saying why;
 * - formats add small trailing links on the row (other file types of it).
 * - danger paints the row (label and icon) rose, e.g. a delete action.
 * - help is the row's data-help anchor (Help Center figures ring it with the menu open).
 *
 * Menu pattern (WAI-ARIA APG): aria-haspopup/expanded on the button, arrow
 * keys, Home/End, Esc returns focus to the button, Tab or a click outside
 * closes. In a phone action sheet it draws as a heading + one row per item.
 */
const props = defineProps({
    label: { type: String, required: true },
    icon: { type: String, required: true },
    items: { type: Array, required: true },
    align: { type: String, default: 'end' }, // end | start: which edge of the button the menu lines up with
    variant: { type: String, default: 'neutral' }, // the toolbar button's IconButton variant (primary for a page's main action)
});

const sheet = inject('sheetScope', null);
const inSheet = computed(() => sheet?.kind === 'action');

const open = ref(false);
const root = ref(null);
const menu = ref(null);
const trigger = ref(null);
const menuId = `menu-${Math.random().toString(36).slice(2, 9)}`;

const visible = computed(() => props.items.filter(Boolean));

function entries() {
    return menu.value ? [...menu.value.querySelectorAll('[role="menuitem"]')] : [];
}

function focusAt(index) {
    const list = entries();
    if (!list.length) return;
    list[(index + list.length) % list.length].focus();
}

// The menu lines up with the `align` edge of the button, unless that pushes it off
// the screen (a wrapped toolbar on a phone puts the button on the other side): then it
// lines up with the other edge.
const flipped = ref(false);
const side = computed(() => ((props.align === 'start') !== flipped.value ? 'start-0' : 'end-0'));

function keepOnScreen() {
    const box = menu.value?.getBoundingClientRect();
    if (box && (box.left < 0 || box.right > document.documentElement.clientWidth)) flipped.value = true;
}

async function show(focusFirst = false) {
    flipped.value = false;
    open.value = true;
    await nextTick();
    keepOnScreen();
    if (focusFirst) focusAt(0);
}

function close(returnFocus = false) {
    if (!open.value) return;
    open.value = false;
    if (returnFocus) {
        const el = trigger.value?.$el ?? trigger.value;
        el?.focus?.();
    }
}

function toggle() {
    if (open.value) close();
    else show(false);
}

function onTriggerKey(e) {
    if (e.key === 'ArrowDown' || e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        show(true);
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        show(false).then(() => focusAt(-1));
    }
}

function onMenuKey(e) {
    const list = entries();
    const at = list.indexOf(document.activeElement);
    if (e.key === 'ArrowDown') { e.preventDefault(); focusAt(at + 1); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); focusAt(at - 1); }
    else if (e.key === 'Home') { e.preventDefault(); focusAt(0); }
    else if (e.key === 'End') { e.preventDefault(); focusAt(-1); }
    else if (e.key === 'Escape') { e.preventDefault(); close(true); }
    else if (e.key === 'Tab') close();
}

function run(item, e) {
    if (item.disabled) {
        e?.preventDefault();
        return;
    }
    close();
    if (inSheet.value) setTimeout(() => sheet.done(), 0);
    item.onClick?.();
}

function runFormat() {
    close();
    if (inSheet.value) setTimeout(() => sheet.done(), 0);
}

const outside = (e) => {
    if (open.value && root.value && !root.value.contains(e.target)) close();
};
onMounted(() => document.addEventListener('pointerdown', outside));
onBeforeUnmount(() => document.removeEventListener('pointerdown', outside));

const ROW = 'flex w-full items-start gap-3 px-3 py-2 text-start text-sm transition-colors focus:outline-none';
const ROW_ON = 'text-slate-700 hover:bg-slate-100 focus-visible:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-700/60 dark:focus-visible:bg-slate-700/60';
const ROW_OFF = 'cursor-not-allowed text-slate-400 dark:text-slate-500';
const ROW_DANGER = 'text-rose-700 dark:text-rose-300';
const HOVER_DANGER = 'hover:bg-rose-50 dark:hover:bg-rose-500/10';
const CHIP = 'rounded-md px-1.5 py-0.5 text-xs font-medium text-slate-500 ring-1 ring-slate-200 hover:bg-white hover:text-slate-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary-500 dark:text-slate-400 dark:ring-slate-600 dark:hover:bg-slate-800 dark:hover:text-white';
</script>

<template>
    <!-- Phone action sheet: heading + rows -->
    <div v-if="inSheet" role="group" :aria-label="label">
        <p class="flex min-h-11 items-center gap-3 px-3 text-sm font-medium text-slate-700 dark:text-slate-200">
            <Icon :name="icon" class="text-[1.1em] text-slate-500 dark:text-slate-400" />
            {{ label }}
        </p>
        <div v-for="item in visible" :key="item.key" class="flex items-center gap-2 pe-3">
            <component
                :is="item.href && !item.disabled ? 'a' : 'button'"
                :href="item.disabled ? undefined : item.href"
                :target="item.href ? item.target : undefined"
                :type="item.href && !item.disabled ? undefined : 'button'"
                :aria-disabled="item.disabled ? 'true' : undefined"
                :data-help="item.help"
                class="flex min-h-11 min-w-0 flex-1 flex-col justify-center rounded-lg py-1.5 pe-3 ps-11 text-start text-sm"
                :class="item.disabled ? ROW_OFF : item.danger ? [ROW_DANGER, HOVER_DANGER] : 'text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800'"
                @click="run(item, $event)"
            >
                <span>{{ item.label }}</span>
                <span v-if="item.disabled ? item.disabledHint : item.hint" class="text-xs text-slate-400 dark:text-slate-500">
                    {{ item.disabled ? item.disabledHint : item.hint }}
                </span>
            </component>
            <template v-if="item.formats && !item.disabled">
                <a v-for="f in item.formats" :key="f.key" :href="f.href" :target="f.target" :download="f.download ? '' : null"
                   :class="CHIP" @click="runFormat">{{ f.label }}</a>
            </template>
        </div>
    </div>

    <!-- Toolbar: icon button + menu -->
    <div v-else ref="root" class="relative">
        <IconButton
            ref="trigger"
            :icon="icon"
            :label="label"
            :variant="variant"
            aria-haspopup="menu"
            :aria-expanded="open ? 'true' : 'false'"
            :aria-controls="menuId"
            @click="toggle"
            @keydown="onTriggerKey"
        >
            <Icon name="chevron" class="ms-0.5 text-[0.85em] opacity-60 transition-transform" :class="open ? 'rotate-180' : ''" />
        </IconButton>

        <Transition
            enter-active-class="transition ease-out duration-150"
            enter-from-class="opacity-0 -translate-y-1"
            enter-to-class="opacity-100 translate-y-0"
            leave-active-class="transition ease-in duration-75"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-show="open"
                :id="menuId"
                ref="menu"
                role="menu"
                :aria-label="label"
                class="absolute top-full z-50 mt-2 w-72 overflow-hidden rounded-xl bg-white py-1.5 shadow-lg ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-white/10"
                :class="side"
                @keydown="onMenuKey"
            >
                <div v-for="item in visible" :key="item.key" class="group flex items-center" :class="item.disabled ? '' : item.danger ? HOVER_DANGER : 'hover:bg-slate-100 dark:hover:bg-slate-700/60'">
                    <component
                        :is="item.href && !item.disabled ? 'a' : 'button'"
                        role="menuitem"
                        tabindex="-1"
                        :href="item.disabled ? undefined : item.href"
                        :target="item.href ? item.target : undefined"
                        :type="item.href && !item.disabled ? undefined : 'button'"
                        :aria-disabled="item.disabled ? 'true' : undefined"
                        :data-help="item.help"
                        :class="[ROW, item.disabled ? ROW_OFF : item.danger ? ROW_DANGER : ROW_ON, 'min-w-0 flex-1 hover:bg-transparent dark:hover:bg-transparent']"
                        @click="run(item, $event)"
                    >
                        <Icon :name="item.icon" class="mt-0.5 shrink-0 text-base" :class="item.disabled ? 'text-slate-300 dark:text-slate-600' : item.danger ? 'text-rose-600 dark:text-rose-300' : 'text-slate-400 dark:text-slate-400'" />
                        <span class="min-w-0">
                            <span class="block font-medium">{{ item.label }}</span>
                            <span v-if="item.disabled ? item.disabledHint : item.hint" class="block text-xs font-normal text-slate-500 dark:text-slate-400">
                                {{ item.disabled ? item.disabledHint : item.hint }}
                            </span>
                        </span>
                    </component>
                    <div v-if="item.formats && !item.disabled" class="flex shrink-0 items-center gap-1 pe-3">
                        <a v-for="f in item.formats" :key="f.key" role="menuitem" tabindex="-1" :href="f.href" :target="f.target"
                           :download="f.download ? '' : null" :aria-label="`${item.label} — ${f.label}`" :class="CHIP" @click="runFormat">{{ f.label }}</a>
                    </div>
                </div>
            </div>
        </Transition>
    </div>
</template>
