<script setup>
import { onUnmounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Icon.vue';

// A panel that slides up from the bottom of a phone screen. Native <dialog> +
// showModal() (like Modal.vue): Esc, focus trap and the backdrop come from the
// browser. The content stays mounted while closed, so a child's own modal or
// state survives the sheet closing.
const props = defineProps({
    show: { type: Boolean, default: false },
    title: { type: String, default: '' },
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const dialog = ref(null);

watch(() => props.show, (open) => {
    if (!dialog.value) return;
    if (open && !dialog.value.open) {
        document.body.style.overflow = 'hidden';
        dialog.value.showModal();
    } else if (!open && dialog.value.open) {
        document.body.style.overflow = '';
        dialog.value.close();
    }
}, { immediate: true, flush: 'post' });

onUnmounted(() => { document.body.style.overflow = ''; });

// Esc fires `cancel`: let the owner flip `show` instead of closing behind its back.
function onCancel(event) {
    event.preventDefault();
    emit('close');
}

// A click on the dialog element itself (not its panel) is a click on the backdrop.
function onClick(event) {
    if (event.target === dialog.value) emit('close');
}

// The dialog can close natively while `show` is still true; release the scroll lock.
function onClose() { document.body.style.overflow = ''; }
</script>

<template>
    <Teleport to="body">
        <dialog
            ref="dialog"
            :aria-label="title || undefined"
            class="m-0 mt-auto max-h-none w-full max-w-none bg-transparent p-0 backdrop:bg-slate-900/60 backdrop:backdrop-blur-sm"
            @cancel="onCancel"
            @click="onClick"
            @close="onClose"
        >
            <div class="flex max-h-[85vh] flex-col rounded-t-2xl bg-white pb-[env(safe-area-inset-bottom)] shadow-xl ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-700">
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-1 dark:border-slate-800">
                    <h2 class="min-w-0 truncate text-base font-semibold text-slate-900 dark:text-slate-100">{{ title }}</h2>
                    <button
                        type="button"
                        :aria-label="t('close')"
                        class="-me-2 flex h-11 w-11 shrink-0 items-center justify-center rounded-lg text-xl text-slate-500 hover:bg-slate-100 hover:text-slate-800 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-200"
                        @click="emit('close')"
                    >
                        <Icon name="close" />
                    </button>
                </div>
                <div class="min-h-0 flex-1 overflow-y-auto p-2">
                    <slot />
                </div>
                <div v-if="$slots.footer" class="border-t border-slate-200 px-4 py-3 dark:border-slate-800">
                    <slot name="footer" />
                </div>
            </div>
        </dialog>
    </Teleport>
</template>
