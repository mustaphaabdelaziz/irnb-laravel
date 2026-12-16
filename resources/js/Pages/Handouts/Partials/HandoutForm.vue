<script setup>
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import IconButton from '@/Components/IconButton.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { categoriesForBranches } from '@/lib/categoryPicker';
import { sportLabeller } from '@/lib/sportLabels';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    categories: { type: Array, default: () => [] },
    branches: { type: Array, default: () => [] },
    // Every status but "left".
    playerStatuses: { type: Array, default: () => [] },
    handout: { type: Object, default: null },
});

const isEdit = !!props.handout;
const h = props.handout ?? {};

const form = useForm({
    name: h.name || '',
    details: h.details || '',
    is_active: h.is_active ?? true,
    pieces: h.pieces?.length ? h.pieces.map((p) => ({ id: p.id, name: p.name })) : [{ id: null, name: '' }],
    branch_ids: h.branches?.map((b) => b.id) || [],
    category_ids: h.categories?.map((c) => c.id) || [],
    // None saved means every status: all start ticked.
    status_ids: h.statuses?.length ? h.statuses.map((s) => s.id) : props.playerStatuses.map((s) => s.id),
});

const savedCategoryIds = h.categories?.map((c) => c.id) || [];
const offeredCategories = computed(() => categoriesForBranches(props.categories, form.branch_ids, savedCategoryIds));
const categoryLabel = computed(() => sportLabeller(offeredCategories.value, (c) => c.localized_name || c.name));

// Unticking a branch takes back its categories: the server would refuse them anyway.
watch(() => form.branch_ids, () => {
    form.category_ids = form.category_ids.filter((id) => offeredCategories.value.some((c) => c.id === id));
}, { deep: true });

function addPiece() {
    form.pieces.push({ id: null, name: '' });
}
function removePiece(i) {
    form.pieces.splice(i, 1);
}
function movePiece(i, step) {
    const j = i + step;
    if (j < 0 || j >= form.pieces.length) return;
    const [piece] = form.pieces.splice(i, 1);
    form.pieces.splice(j, 0, piece);
}

function submit() {
    if (isEdit) form.put(route('handouts.update', props.handout.id));
    else form.post(route('handouts.store'));
}
</script>

<template>
    <form @submit.prevent="submit" class="mx-auto max-w-2xl space-y-6">
        <div class="space-y-5 rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
            <div data-help="handout-name">
                <InputLabel for="name" :value="t('handout.name')" />
                <TextInput id="name" v-model="form.name" class="mt-1 w-full" required />
                <InputError :message="form.errors.name" class="mt-1" />
            </div>

            <div>
                <InputLabel for="details" :value="t('handout.details')" />
                <textarea id="details" v-model="form.details" rows="2"
                    class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-900" />
                <InputError :message="form.errors.details" class="mt-1" />
            </div>

            <!-- Pieces: one tick per piece for each player. -->
            <div data-help="handout-pieces">
                <InputLabel :value="t('handout.pieces')" />
                <p class="mb-2 text-xs text-slate-500 dark:text-slate-400">{{ t('handout.pieces_hint') }}</p>
                <div class="space-y-2">
                    <div v-for="(piece, i) in form.pieces" :key="piece.id ?? `new-${i}`" class="flex items-center gap-2">
                        <TextInput v-model="piece.name" class="flex-1" :aria-label="t('handout.piece_name')" :placeholder="t('handout.piece_name')" required />
                        <IconButton icon="chevron" icon-class="rotate-180" :label="t('handout.move_up')" plain size="sm" icon-only :disabled="i === 0" @click="movePiece(i, -1)" />
                        <IconButton icon="chevron" :label="t('handout.move_down')" plain size="sm" icon-only :disabled="i === form.pieces.length - 1" @click="movePiece(i, 1)" />
                        <IconButton icon="trash" :label="t('handout.remove_piece')" variant="danger" plain size="sm" icon-only :disabled="form.pieces.length === 1" @click="removePiece(i)" />
                    </div>
                </div>
                <InputError :message="form.errors.pieces" class="mt-1" />
                <IconButton icon="plus" :label="t('handout.add_piece')" size="sm" class="mt-2" @click="addPiece" />
            </div>

            <div v-if="branches.length" data-help="handout-branches">
                <InputLabel :value="t('branches')" />
                <p class="mb-2 text-xs text-slate-500 dark:text-slate-400">{{ t('handout.branches_hint') }}</p>
                <div class="flex flex-wrap gap-3">
                    <label v-for="b in branches" :key="b.id" class="flex items-center gap-2">
                        <input type="checkbox" :value="b.id" v-model="form.branch_ids" class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                        <span class="text-sm">{{ b.localized_name || b.name }}</span>
                    </label>
                </div>
                <InputError :message="form.errors.branch_ids" class="mt-1" />
            </div>

            <div data-help="handout-categories">
                <InputLabel :value="t('categories')" />
                <p class="mb-2 text-xs text-slate-500 dark:text-slate-400">{{ t('handout.categories_hint') }}</p>
                <div class="flex flex-wrap gap-3">
                    <label v-for="cat in offeredCategories" :key="cat.id" class="flex items-center gap-2">
                        <input type="checkbox" :value="cat.id" v-model="form.category_ids" class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                        <span class="text-sm">{{ categoryLabel(cat) }}</span>
                    </label>
                </div>
                <InputError :message="form.errors.category_ids" class="mt-1" />
            </div>

            <div v-if="playerStatuses.length" data-help="handout-statuses">
                <InputLabel :value="t('handout.statuses')" />
                <p class="mb-2 text-xs text-slate-500 dark:text-slate-400">{{ t('handout.statuses_hint') }}</p>
                <div class="flex flex-wrap gap-3">
                    <label v-for="s in playerStatuses" :key="s.id" class="flex items-center gap-2">
                        <input type="checkbox" :value="s.id" v-model="form.status_ids" class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                        <span class="text-sm">{{ s.name }}</span>
                    </label>
                </div>
                <InputError :message="form.errors.status_ids || form.errors['status_ids.0']" class="mt-1" />
            </div>

            <label class="flex items-center gap-2">
                <input type="checkbox" v-model="form.is_active" class="rounded border-gray-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                <span class="text-sm text-slate-700 dark:text-slate-200">{{ t('handout.active') }}</span>
            </label>
        </div>

        <div class="flex items-center justify-end gap-3">
            <Link :href="route('handouts.index')"><SecondaryButton type="button">{{ t('cancel') }}</SecondaryButton></Link>
            <PrimaryButton :disabled="form.processing" data-help="handout-save">{{ t('save') }}</PrimaryButton>
        </div>
    </form>
</template>
