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
// Desktop columns: name · sessions · period · actions (phone stacks them).
const cols = 'md:grid-cols-[minmax(0,1.2fr)_8rem_minmax(0,1.3fr)_minmax(0,2.6fr)] md:gap-x-6';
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
            <!-- A grid list, not a scrolling table: an overflow container would clip the coach picker's list. -->
            <div class="rounded-2xl bg-white shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <div :class="[cols, 'hidden rounded-t-2xl border-b border-slate-200 bg-slate-50 px-4 py-3 text-xs font-semibold uppercase text-slate-500 md:grid dark:border-slate-800 dark:bg-slate-950 dark:text-slate-400']">
                    <span class="text-start">{{ t('name') }}</span>
                    <span class="text-end">{{ t('coach.legacy.sessions') }}</span>
                    <span class="text-start">{{ t('coach.legacy.span') }}</span>
                    <span class="text-start">{{ t('actions') }}</span>
                </div>
                <ul class="divide-y divide-slate-100 dark:divide-slate-800">
                    <li v-for="n in names" :key="n.name" :class="[cols, 'grid grid-cols-1 gap-x-3 gap-y-1.5 p-4 text-sm md:items-center md:px-4 md:py-3', { 'opacity-70': n.handled }]">
                        <span class="text-base font-semibold text-slate-900 md:text-sm md:font-medium dark:text-slate-100">{{ n.name }}</span>
                        <span class="text-slate-600 md:text-end tabular-nums dark:text-slate-300">
                            <span class="text-xs text-slate-500 md:hidden dark:text-slate-400">{{ t('coach.legacy.sessions') }}: </span>{{ n.sessions }}
                        </span>
                        <span class="text-slate-600 dark:text-slate-300">
                            <span class="text-xs text-slate-500 md:hidden dark:text-slate-400">{{ t('coach.legacy.span') }}: </span><span class="whitespace-nowrap"><bdi>{{ n.first }}</bdi> → <bdi>{{ n.last }}</bdi></span>
                        </span>
                        <div class="pt-1.5 md:pt-0">
                            <span v-if="n.skipped" class="text-slate-500 dark:text-slate-400">{{ t('coach.legacy.skipped') }}</span>
                            <span v-else-if="n.handled" class="text-emerald-700 dark:text-emerald-400">{{ t('coach.legacy.linked_to', { name: n.coach ?? '—', count: n.linked }, n.linked) }}</span>
                            <div v-else-if="can('coaches', 'add')" class="flex flex-col gap-2 md:flex-row md:flex-wrap md:items-center">
                                <SearchableSelect v-model="pickOf(n.name).coach_id" :options="coachOptions" :placeholder="t('coach.legacy.pick')" class="w-full md:w-auto md:min-w-56 md:flex-1 [&>button]:mt-0 [&>button]:py-2.5 md:[&>button]:py-2" />
                                <input v-if="canEditMoney && isPaid(pickOf(n.name).coach_id)" v-model="pickOf(n.name).rate" type="number" inputmode="decimal" min="0" step="0.01" :placeholder="t('coach.legacy.rate_hint')" :aria-label="t('coach.rate_per_session')" :class="[input, 'w-full py-2.5 md:w-44 md:py-2']" />
                                <div class="flex gap-2">
                                    <button type="button" :disabled="!pickOf(n.name).coach_id || busy[n.name]" class="flex-1 rounded-lg bg-primary-600 px-3 py-2.5 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50 md:flex-none md:py-1.5" @click="send(n.name, pickOf(n.name).coach_id)">{{ t('coach.legacy.do_link') }}</button>
                                    <button type="button" :disabled="busy[n.name]" class="flex-1 rounded-lg px-3 py-2.5 text-sm text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50 disabled:opacity-50 md:flex-none md:py-1.5 dark:text-slate-300 dark:ring-slate-700 dark:hover:bg-slate-800" @click="send(n.name, null)">{{ t('coach.legacy.skip') }}</button>
                                </div>
                            </div>
                        </div>
                    </li>
                    <li v-if="!names.length" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">{{ t('coach.legacy.none') }}</li>
                </ul>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
