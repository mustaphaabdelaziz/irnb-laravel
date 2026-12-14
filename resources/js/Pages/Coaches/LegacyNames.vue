<script setup>
import { computed, reactive } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import InputError from '@/Components/InputError.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { useCan } from '@/Composables/useCan.js';

const props = defineProps({
    names: { type: Array, default: () => [] }, // [{ name, sessions, first, last, coach, handled, skipped, linked }]
    coachOptions: { type: Array, default: () => [] }, // [{ value, label, description, is_paid }]
    canEditMoney: { type: Boolean, default: false },
});
const { t } = useI18n();
const { can } = useCan();
const page = usePage();
const error = computed(() => page.props.errors?.name);
const tr = (e) => (typeof e === 'string' && e.startsWith('coach.') ? t(e) : e);
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800';

const picks = reactive({});
const pickOf = (name) => (picks[name] ??= { coach_id: '', rate: '' });
const isPaid = (id) => props.coachOptions.find((o) => o.value === id)?.is_paid ?? false;
const busy = reactive({});
function send(name, coachId) {
    const pick = pickOf(name);
    router.post(route('coaches.legacy-names.store'), {
        name,
        coach_id: coachId || null,
        rate: coachId && props.canEditMoney && isPaid(coachId) && pick.rate !== '' ? pick.rate : null,
    }, { preserveScroll: true, onStart: () => (busy[name] = true), onFinish: () => (busy[name] = false) });
}
</script>

<template>
    <Head :title="t('coach.legacy.title')" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center gap-2">
                <Link :href="route('coaches.index')" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ t('coaches') }}</Link>
                <span class="text-slate-400">/</span>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ t('coach.legacy.title') }}</h1>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <p class="text-sm text-slate-600 dark:text-slate-300">{{ t('coach.legacy.intro') }}</p>
            <InputError :message="tr(error)" />
            <div class="overflow-x-auto rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                    <thead class="bg-slate-50 dark:bg-slate-950">
                        <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                            <th class="px-4 py-3 text-start">{{ t('name') }}</th>
                            <th class="px-4 py-3 text-end">{{ t('coach.legacy.sessions') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('coach.legacy.span') }}</th>
                            <th class="px-4 py-3 text-start">{{ t('actions') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="n in names" :key="n.name" :class="{ 'opacity-70': n.handled }">
                            <td class="px-4 py-3 font-medium text-slate-900 dark:text-slate-100">{{ n.name }}</td>
                            <td class="px-4 py-3 text-end tabular-nums">{{ n.sessions }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-slate-600 dark:text-slate-300">{{ n.first }} → {{ n.last }}</td>
                            <td class="px-4 py-3">
                                <span v-if="n.skipped" class="text-slate-500 dark:text-slate-400">{{ t('coach.legacy.skipped') }}</span>
                                <span v-else-if="n.handled" class="text-emerald-700 dark:text-emerald-400">{{ t('coach.legacy.linked_to', { name: n.coach ?? '—', count: n.linked }, n.linked) }}</span>
                                <div v-else-if="can('coaches', 'add')" class="flex flex-wrap items-center gap-2">
                                    <SearchableSelect v-model="pickOf(n.name).coach_id" :options="coachOptions" :placeholder="t('coach.legacy.pick')" class="min-w-56" />
                                    <input v-if="canEditMoney && isPaid(pickOf(n.name).coach_id)" v-model="pickOf(n.name).rate" type="number" min="0" step="0.01" :placeholder="t('coach.legacy.rate_hint')" :aria-label="t('coach.rate_per_session')" :class="[input, 'w-44']" />
                                    <button type="button" :disabled="!pickOf(n.name).coach_id || busy[n.name]" class="rounded-lg bg-primary-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50" @click="send(n.name, pickOf(n.name).coach_id)">{{ t('coach.legacy.do_link') }}</button>
                                    <button type="button" :disabled="busy[n.name]" class="rounded-lg px-3 py-1.5 text-sm text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800" @click="send(n.name, null)">{{ t('coach.legacy.skip') }}</button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="!names.length">
                            <td colspan="4" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">{{ t('coach.legacy.none') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
