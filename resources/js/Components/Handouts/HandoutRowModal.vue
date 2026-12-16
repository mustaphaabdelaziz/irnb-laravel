<script setup>
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { useForm } from '@inertiajs/vue3';
import { watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { rowPayload } from '@/lib/handouts';

const props = defineProps({
    show: { type: Boolean, default: false },
    row: { type: Object, default: null },
    pieces: { type: Array, default: () => [] },
    title: { type: String, default: '' },
    action: { type: String, default: '' },
});
const emit = defineEmits(['close']);
const { t } = useI18n();

const form = useForm(rowPayload({}));

// Each opening starts from the row as saved.
watch(() => [props.show, props.row], () => {
    if (!props.show || !props.row) return;
    const data = rowPayload(props.row);
    Object.assign(form, data);
    form.defaults(data);
    form.clearErrors();
}, { immediate: true });

function save() {
    form.put(props.action, { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :show="show" max-width="lg" @close="emit('close')">
        <form class="space-y-4 p-6" @submit.prevent="save">
            <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('handout.edit_row') }}</h3>
            <p v-if="title" class="text-sm text-slate-500 dark:text-slate-400">{{ title }}</p>

            <fieldset data-help="handout-row-pieces">
                <legend class="text-sm font-medium text-slate-700 dark:text-slate-200">{{ t('handout.pieces') }}</legend>
                <div class="mt-2 flex flex-wrap gap-3">
                    <label v-for="p in pieces" :key="p.id" class="flex items-center gap-2">
                        <input type="checkbox" :value="p.id" v-model="form.piece_ids" class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                        <span class="text-sm">{{ p.name }}</span>
                    </label>
                </div>
                <InputError :message="form.errors.piece_ids || form.errors['piece_ids.0']" class="mt-1" />
            </fieldset>

            <div class="grid gap-3 sm:grid-cols-3">
                <div>
                    <InputLabel for="taken_at" :value="t('handout.taken_at')" />
                    <TextInput id="taken_at" v-model="form.taken_at" type="date" class="mt-1 w-full" />
                    <InputError :message="form.errors.taken_at" class="mt-1" />
                </div>
                <div>
                    <InputLabel for="size" :value="t('handout.size')" />
                    <TextInput id="size" v-model="form.size" maxlength="30" class="mt-1 w-full" />
                    <InputError :message="form.errors.size" class="mt-1" />
                </div>
                <div>
                    <InputLabel for="shirt_number" :value="t('handout.shirt_number')" />
                    <TextInput id="shirt_number" v-model="form.shirt_number" maxlength="10" class="mt-1 w-full" />
                    <InputError :message="form.errors.shirt_number" class="mt-1" />
                </div>
            </div>

            <div>
                <InputLabel for="note" :value="t('handout.note')" />
                <textarea id="note" v-model="form.note" rows="2" maxlength="1000"
                    class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-900" />
                <InputError :message="form.errors.note" class="mt-1" />
            </div>

            <p v-if="row?.handed_by_name" class="text-xs text-slate-500 dark:text-slate-400">{{ t('handout.handed_by') }}: {{ row.handed_by_name }}</p>

            <div class="flex justify-end gap-3">
                <SecondaryButton type="button" @click="emit('close')">{{ t('cancel') }}</SecondaryButton>
                <PrimaryButton :disabled="form.processing">{{ t('save') }}</PrimaryButton>
            </div>
        </form>
    </Modal>
</template>
