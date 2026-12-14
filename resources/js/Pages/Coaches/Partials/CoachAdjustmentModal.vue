<script setup>
import { watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    coachId: { type: Number, required: true },
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const input = 'mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm dark:border-slate-700 dark:bg-slate-900';

const form = useForm({ kind: 'bonus', amount: '', date: new Date().toLocaleDateString('en-CA'), reason: '' });
watch(() => props.show, (open) => {
    if (!open) return;
    form.defaults({ kind: 'bonus', amount: '', date: new Date().toLocaleDateString('en-CA'), reason: '' });
    form.reset();
    form.clearErrors();
});

function submit() {
    form.transform((d) => ({ date: d.date, reason: d.reason, amount: d.kind === 'deduction' ? -Math.abs(Number(d.amount || 0)) : Math.abs(Number(d.amount || 0)) }))
        .post(route('coaches.adjustments.store', props.coachId), { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :show="show" max-width="md" @close="emit('close')">
        <form class="space-y-4 p-6" @submit.prevent="submit">
            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('coach.adjust.title') }}</h2>
            <div class="flex gap-4 text-sm">
                <label class="flex items-center gap-2"><input v-model="form.kind" type="radio" value="bonus" /> {{ t('coach.money.bonus') }}</label>
                <label class="flex items-center gap-2"><input v-model="form.kind" type="radio" value="deduction" /> {{ t('coach.money.deduction') }}</label>
            </div>
            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('coach.money.amount') }}
                <input v-model="form.amount" type="number" step="0.01" min="0" dir="ltr" :class="input" />
                <InputError :message="form.errors.amount" class="mt-1" />
            </label>
            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('att.date') }}
                <input v-model="form.date" type="date" :class="input" />
                <InputError :message="form.errors.date" class="mt-1" />
            </label>
            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('coach.money.reason') }}
                <input v-model="form.reason" type="text" maxlength="255" :class="input" />
                <InputError :message="form.errors.reason" class="mt-1" />
            </label>
            <div class="flex justify-end gap-2">
                <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-700 ring-1 ring-slate-300 dark:text-slate-200 dark:ring-slate-700" @click="emit('close')">{{ t('cancel') }}</button>
                <button type="submit" :disabled="form.processing" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">{{ t('coach.adjust.submit') }}</button>
            </div>
        </form>
    </Modal>
</template>
