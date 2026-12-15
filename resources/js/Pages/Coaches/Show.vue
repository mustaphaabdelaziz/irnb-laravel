<script setup>
import { reactive, ref } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import IconButton from '@/Components/IconButton.vue';
import CoachAdjustmentModal from '@/Pages/Coaches/Partials/CoachAdjustmentModal.vue';
import CoachPayModal from '@/Pages/Coaches/Partials/CoachPayModal.vue';
import { useCan } from '@/Composables/useCan.js';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { signedMoney } from '@/lib/signedMoney.js';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const props = defineProps({
    coach: { type: Object, required: true },
    slots: { type: Array, default: () => [] },
    teams: { type: Array, default: () => [] },
    range: { type: Object, required: true },
    sessions: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    unanswered: { type: Array, default: () => [] },
    canSeeMoney: { type: Boolean, default: false },
    money: { type: Object, default: null },
    canPay: { type: Boolean, default: false },
    payOptions: { type: Object, default: null },
});
const { t, locale } = useI18n();
const { can } = useCan();
const isPhone = useIsPhone();

const filters = reactive({ from: props.range.from, to: props.range.to });
const apply = () => router.get(route('coaches.show', props.coach.id), { ...filters }, { preserveScroll: true });

// ISO weekday (1 = Monday): 1 January 2024 was a Monday.
const weekdayName = (n) => new Date(Date.UTC(2024, 0, n)).toLocaleDateString(locale.value, { weekday: 'long', timeZone: 'UTC' });
// One money format for the whole page, the app's own (useFormatMoney): "1 500,00".
const { formatMoney } = useFormatMoney();
const fmtMoney = (v) => (v === null || v === undefined || v === '' ? '—' : formatMoney(v));
// Bonuses and deductions carry their sign first ("-200,00"); shown in a dir="ltr" isolate.
const fmtSigned = (v) => signedMoney(v, formatMoney);
const presenceLabel = (row) => (row.state === 'cancelled' ? t('att.state.cancelled') : t(`coach.presence.${row.presence ?? 'none'}`));
const presenceClass = (row) => {
    if (row.state === 'cancelled') return 'text-slate-400 line-through dark:text-slate-500';
    return { present: 'text-emerald-700 dark:text-emerald-400', absent: 'text-rose-700 dark:text-rose-400' }[row.presence] ?? 'text-slate-500 dark:text-slate-400';
};
const card = 'rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800';
const input = 'rounded-lg border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-800';
const sep = () => (locale.value === 'ar' ? '، ' : ', ');

const paying = ref(false);
const adjusting = ref(false);
const deleting = ref(null);
const deletingBusy = ref(false);
const destroyAdjustment = () => router.delete(route('coaches.adjustments.destroy', [props.coach.id, deleting.value]), {
    preserveScroll: true,
    onStart: () => (deletingBusy.value = true),
    onFinish: () => { deletingBusy.value = false; deleting.value = null; },
});
const signed = (v) => (Number(v) < 0 ? 'text-rose-700 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400');
const statusClass = (s) => ({
    paid: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    partial: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300',
    unpaid: 'bg-rose-100 text-rose-800 dark:bg-rose-500/15 dark:text-rose-300',
}[s] ?? '');
const stateClass = (s) => (s === 'pending' ? 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-300' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300');
// Formatted chip values. Deductions read negative, as in the bonuses and deductions table.
const chips = () => (props.money ? [
    ['opening', fmtMoney(props.money.range.opening)],
    ['earned', fmtMoney(props.money.range.totals.earned)],
    ['deductions', fmtSigned(-Number(props.money.range.totals.deductions))],
    ['paid_gross', fmtMoney(props.money.range.totals.paid_gross)],
    ['withheld', fmtMoney(props.money.range.totals.withheld)],
    ['net_paid', fmtMoney(props.money.range.totals.net_paid)],
    ['closing', fmtMoney(props.money.range.closing)],
] : []);
</script>

<template>
    <Head :title="coach.name" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center gap-2">
                <Link :href="route('coaches.index')" class="text-sm text-primary-700 hover:underline dark:text-primary-300">{{ t('coaches') }}</Link>
                <span class="text-slate-400">/</span>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ coach.name }}</h1>
                <span v-for="b in coach.branch_names ?? []" :key="b" class="rounded bg-primary-50 px-2 py-0.5 text-xs font-medium text-primary-800 dark:bg-primary-500/15 dark:text-primary-300">{{ b }}</span>
                <span class="rounded bg-slate-100 px-2 py-0.5 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ t('coach.kind.' + coach.kind) }}</span>
                <span v-if="canSeeMoney" class="rounded px-2 py-0.5 text-xs" :class="coach.is_paid ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300' : 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300'">{{ coach.is_paid ? t('coach.paid') : t('coach.volunteer') }}</span>
                <span v-if="!coach.is_active" class="text-xs text-amber-700 dark:text-amber-300">{{ t('coach.inactive') }}</span>
            </div>
        </template>

        <div class="mx-auto max-w-6xl space-y-4">
            <section v-if="money" :class="card">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <div class="text-xs text-slate-500 dark:text-slate-400">{{ Number(money.balance) < 0 ? t('coach.money.advance') : t('coach.money.balance') }}</div>
                        <div class="text-2xl font-bold tabular-nums" :class="Number(money.balance) < 0 ? 'text-emerald-700 dark:text-emerald-400' : 'text-slate-900 dark:text-slate-100'">{{ fmtMoney(Math.abs(Number(money.balance))) }}</div>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <IconButton v-if="canPay" icon="wallet" variant="primary" :label="t('coach.pay_form.button')" @click="paying = true" />
                        <IconButton v-if="canPay" icon="plus" :label="t('coach.adjust.button')" @click="adjusting = true" />
                        <IconButton :href="route('coaches.statement', { coach: coach.id, from: range.from, to: range.to })" external target="_blank" icon="print" :label="t('coach.statement.print')" />
                    </div>
                </div>
            </section>

            <section :class="card">
                <h2 class="mb-3 font-bold text-slate-900 dark:text-slate-100">{{ t('coach.page.assignments') }}</h2>
                <p v-if="!slots.length && !teams.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.page.no_slots') }}</p>
                <!-- Phones: one card per slot (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone && slots.length" bare class="-mx-4" :items="slots">
                    <template #title="{ item: s }">{{ s.where }}</template>
                    <template #meta="{ item: s }">
                        <span>{{ weekdayName(s.weekday) }}</span>
                        <span dir="ltr">{{ s.time }}</span>
                        <span>{{ t(`comp.coach_${s.role}`) }}</span>
                    </template>
                    <template v-if="canSeeMoney" #aside="{ item: s }">{{ fmtMoney(s.rate ?? coach.default_rate) }}</template>
                </PhoneCardList>
                <table v-else-if="slots.length" class="w-full text-sm">
                    <tbody>
                        <tr v-for="s in slots" :key="s.id" class="border-t border-slate-100 first:border-0 dark:border-slate-800">
                            <td class="py-2 font-medium text-slate-800 dark:text-slate-200">{{ s.where }}</td>
                            <td>{{ weekdayName(s.weekday) }}</td>
                            <td dir="ltr" class="text-start">{{ s.time }}</td>
                            <td>{{ t(`comp.coach_${s.role}`) }}</td>
                            <td v-if="canSeeMoney" class="text-end tabular-nums">{{ fmtMoney(s.rate ?? coach.default_rate) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="teams.length" class="mt-3 text-sm text-slate-600 dark:text-slate-300">{{ t('coach.teams') }}: {{ teams.map((x) => x.name).join(sep()) }}</p>
            </section>

            <section :class="card">
                <div class="flex flex-wrap items-end gap-2">
                    <label class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.page.from') }}<input v-model="filters.from" type="date" :class="[input, 'block']" /></label>
                    <label class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.page.to') }}<input v-model="filters.to" type="date" :class="[input, 'block']" /></label>
                    <button type="button" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700" @click="apply">{{ t('coach.page.apply') }}</button>
                </div>
                <div class="mt-3 flex flex-wrap gap-2 text-sm">
                    <span class="rounded-lg bg-emerald-50 px-3 py-1 text-emerald-800 dark:bg-emerald-500/10 dark:text-emerald-300">{{ t('coach.page.counted') }}: <b>{{ totals.counted }}</b></span>
                    <span class="rounded-lg bg-rose-50 px-3 py-1 text-rose-800 dark:bg-rose-500/10 dark:text-rose-300">{{ t('coach.page.absences') }}: <b>{{ totals.absent }}</b></span>
                    <span class="rounded-lg bg-sky-50 px-3 py-1 text-sky-800 dark:bg-sky-500/10 dark:text-sky-300">{{ t('coach.page.replacements') }}: <b>{{ totals.replacements }}</b></span>
                    <span class="rounded-lg bg-slate-100 px-3 py-1 text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ t('coach.presence.none') }}: <b>{{ totals.unanswered }}</b></span>
                </div>
                <div v-if="money" class="mt-2 flex flex-wrap gap-2 text-sm">
                    <span v-for="[key, value] in chips()" :key="key" class="rounded-lg bg-slate-100 px-3 py-1 text-slate-700 dark:bg-slate-800 dark:text-slate-300">{{ t(`coach.money.${key}`) }}: <b class="tabular-nums"><bdi dir="ltr">{{ value }}</bdi></b></span>
                </div>
                <!-- Phones: one card per session (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-if="isPhone" bare class="-mx-4 mt-3" :items="sessions" item-key="session_id" :empty-text="t('coach.page.no_sessions')">
                    <template #title="{ item: row }">
                        <Link v-if="can('attendance', 'view')" :href="route('attendance.sessions.show', row.session_id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ row.date }}</Link>
                        <span v-else>{{ row.date }}</span>
                        <span dir="ltr" class="ms-1 font-normal text-slate-500 dark:text-slate-400">{{ row.time }}</span>
                    </template>
                    <template #meta="{ item: row }">
                        <span>{{ row.where }}</span>
                        <span>{{ t(`comp.coach_${row.role}`) }}</span>
                        <span :class="presenceClass(row)">
                            {{ presenceLabel(row) }}
                            <template v-if="row.replaces">({{ t('coach.replaces', { name: row.replaces }) }})</template>
                        </span>
                        <span v-if="money && row.status" class="rounded px-2 py-0.5" :class="statusClass(row.status)">{{ t(`coach.status.${row.status}`) }}</span>
                    </template>
                    <template v-if="canSeeMoney" #aside="{ item: row }">{{ row.counted ? fmtMoney(row.rate) : '—' }}</template>
                </PhoneCardList>
                <div v-else class="mt-3 overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead>
                            <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                                <th class="py-2 text-start">{{ t('att.date') }}</th>
                                <th class="text-start">{{ t('coach.page.session') }}</th>
                                <th class="text-start">{{ t('coach.page.role') }}</th>
                                <th class="text-start">{{ t('coach.page.presence') }}</th>
                                <th v-if="canSeeMoney" class="text-end">{{ t('coach.rate_per_session') }}</th>
                                <th v-if="money" class="ps-3 text-start">{{ t('coach.money.status') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="row in sessions" :key="row.session_id">
                                <td class="whitespace-nowrap py-2">
                                    <Link v-if="can('attendance', 'view')" :href="route('attendance.sessions.show', row.session_id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ row.date }}</Link>
                                    <span v-else>{{ row.date }}</span>
                                    <span dir="ltr" class="ms-1 text-slate-500 dark:text-slate-400">{{ row.time }}</span>
                                </td>
                                <td>{{ row.where }}</td>
                                <td>{{ t(`comp.coach_${row.role}`) }}</td>
                                <td :class="presenceClass(row)">
                                    {{ presenceLabel(row) }}
                                    <span v-if="row.replaces" class="ms-1 text-xs text-slate-500 dark:text-slate-400">({{ t('coach.replaces', { name: row.replaces }) }})</span>
                                </td>
                                <td v-if="canSeeMoney" class="text-end tabular-nums">{{ row.counted ? fmtMoney(row.rate) : '—' }}</td>
                                <td v-if="money" class="whitespace-nowrap ps-3">
                                    <span v-if="row.status" class="rounded px-2 py-0.5 text-xs" :class="statusClass(row.status)">{{ t(`coach.status.${row.status}`) }}</span>
                                    <span v-else class="text-slate-400">—</span>
                                </td>
                            </tr>
                            <tr v-if="!sessions.length">
                                <td :colspan="4 + (canSeeMoney ? 1 : 0) + (money ? 1 : 0)" class="py-6 text-center text-slate-500 dark:text-slate-400">{{ t('coach.page.no_sessions') }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section v-if="money" :class="card">
                <h2 class="mb-2 font-bold text-slate-900 dark:text-slate-100">{{ t('coach.money.payments') }}</h2>
                <p v-if="!money.range.payments.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.money.no_payments') }}</p>
                <!-- Phones: one card per payment (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-else-if="isPhone" bare class="-mx-4" :items="money.range.payments">
                    <template #title="{ item: p }"><span :class="p.state === 'void' ? 'text-slate-400 line-through' : ''">{{ p.date }}</span></template>
                    <template #meta="{ item: p }">
                        <span :class="p.state === 'void' ? 'line-through' : ''">{{ t('coach.money.gross') }}: <span class="tabular-nums">{{ fmtMoney(p.gross) }}</span></span>
                        <span :class="p.state === 'void' ? 'line-through' : ''">{{ t('coach.money.withheld') }}: <span class="tabular-nums">{{ fmtMoney(p.withheld) }}</span></span>
                        <span>
                            {{ t(`coach.method.${p.method}`) }}
                            <template v-if="p.reference">
                                <Link v-if="p.transaction_id && can('transactions', 'view')" :href="route('transactions.show', p.transaction_id)" class="ms-1 text-primary-700 hover:underline dark:text-primary-300">{{ p.reference }}</Link>
                                <Link v-else-if="p.payment_order_id && can('payment_orders', 'view')" :href="route('payment-orders.show', p.payment_order_id)" class="ms-1 text-primary-700 hover:underline dark:text-primary-300">{{ p.reference }}</Link>
                                <span v-else class="ms-1">{{ p.reference }}</span>
                            </template>
                        </span>
                        <span v-if="p.state === 'pending'" class="rounded px-2 py-0.5" :class="stateClass(p.state)">{{ t('coach.payment_state.pending') }}</span>
                        <span v-else-if="p.state === 'void'">{{ t('coach.payment_state.void') }}</span>
                        <span v-else class="rounded px-2 py-0.5" :class="stateClass(p.state)">{{ t('coach.payment_state.counted') }}</span>
                    </template>
                    <template #aside="{ item: p }"><span :title="t('coach.money.net')" :class="p.state === 'void' ? 'text-slate-400 line-through' : ''">{{ fmtMoney(p.net) }}</span></template>
                    <template #actions="{ item: p }">
                        <IconButton v-if="p.state !== 'void'" :href="route('coaches.payments.slip', [coach.id, p.id])" external target="_blank" icon="print" :label="t('coach.slip.print')" plain size="sm" icon-only />
                    </template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead>
                            <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                                <th class="py-2 text-start">{{ t('att.date') }}</th>
                                <th class="text-end">{{ t('coach.money.gross') }}</th>
                                <th class="text-end">{{ t('coach.money.withheld') }}</th>
                                <th class="text-end">{{ t('coach.money.net') }}</th>
                                <th class="ps-3 text-start">{{ t('coach.money.method') }}</th>
                                <th class="ps-3 text-start">{{ t('coach.money.status') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="p in money.range.payments" :key="p.id" :class="p.state === 'void' ? 'line-through text-slate-400' : ''">
                                <td class="whitespace-nowrap py-2">{{ p.date }}</td>
                                <td class="text-end tabular-nums">{{ fmtMoney(p.gross) }}</td>
                                <td class="text-end tabular-nums">{{ fmtMoney(p.withheld) }}</td>
                                <td class="text-end tabular-nums">{{ fmtMoney(p.net) }}</td>
                                <td class="ps-3">
                                    {{ t(`coach.method.${p.method}`) }}
                                    <template v-if="p.reference">
                                        <Link v-if="p.transaction_id && can('transactions', 'view')" :href="route('transactions.show', p.transaction_id)" class="ms-1 text-primary-700 hover:underline dark:text-primary-300">{{ p.reference }}</Link>
                                        <Link v-else-if="p.payment_order_id && can('payment_orders', 'view')" :href="route('payment-orders.show', p.payment_order_id)" class="ms-1 text-primary-700 hover:underline dark:text-primary-300">{{ p.reference }}</Link>
                                        <span v-else class="ms-1 text-slate-500 dark:text-slate-400">{{ p.reference }}</span>
                                    </template>
                                </td>
                                <td class="ps-3">
                                    <span v-if="p.state === 'pending'" class="rounded px-2 py-0.5 text-xs" :class="stateClass(p.state)">{{ t('coach.payment_state.pending') }}</span>
                                    <span v-else-if="p.state === 'void'" class="text-xs">{{ t('coach.payment_state.void') }}</span>
                                    <span v-else class="rounded px-2 py-0.5 text-xs" :class="stateClass(p.state)">{{ t('coach.payment_state.counted') }}</span>
                                </td>
                                <td class="ps-3 text-end">
                                    <a v-if="p.state !== 'void'" :href="route('coaches.payments.slip', [coach.id, p.id])" target="_blank" class="text-primary-700 hover:underline dark:text-primary-300">{{ t('coach.slip.print') }}</a>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section v-if="money" :class="card">
                <h2 class="mb-2 font-bold text-slate-900 dark:text-slate-100">{{ t('coach.money.adjustments') }}</h2>
                <p v-if="!money.range.adjustments.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.money.no_adjustments') }}</p>
                <!-- Phones: one card per adjustment (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-else-if="isPhone" bare class="-mx-4" :items="money.range.adjustments">
                    <template #title="{ item: a }">{{ a.reason || '—' }}</template>
                    <template #meta="{ item: a }"><span>{{ a.date }}</span></template>
                    <template #aside="{ item: a }"><span :class="signed(a.amount)"><bdi dir="ltr">{{ fmtSigned(a.amount) }}</bdi></span></template>
                    <template #actions="{ item: a }">
                        <IconButton v-if="can('finance', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" icon-only @click="deleting = a.id" />
                    </template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-800">
                        <thead>
                            <tr class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">
                                <th class="py-2 text-start">{{ t('att.date') }}</th>
                                <th class="text-end">{{ t('coach.money.amount') }}</th>
                                <th class="ps-3 text-start">{{ t('coach.money.reason') }}</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="a in money.range.adjustments" :key="a.id">
                                <td class="whitespace-nowrap py-2">{{ a.date }}</td>
                                <td class="text-end tabular-nums" :class="signed(a.amount)"><bdi dir="ltr">{{ fmtSigned(a.amount) }}</bdi></td>
                                <td class="ps-3">{{ a.reason }}</td>
                                <td class="text-end">
                                    <IconButton v-if="can('finance', 'delete')" icon="trash" :label="t('delete')" variant="danger" plain size="sm" @click="deleting = a.id" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section :class="card">
                <h2 class="mb-2 font-bold text-slate-900 dark:text-slate-100">{{ t('coach.page.unanswered') }}</h2>
                <p v-if="!unanswered.length" class="text-sm text-slate-500 dark:text-slate-400">{{ t('coach.page.all_answered') }}</p>
                <ul v-else class="space-y-1 text-sm">
                    <li v-for="row in unanswered" :key="row.session_id">
                        <Link v-if="can('attendance', 'view')" :href="route('attendance.sessions.show', row.session_id)" class="text-primary-700 hover:underline dark:text-primary-300">{{ row.date }} · {{ row.where }}</Link>
                        <span v-else>{{ row.date }} · {{ row.where }}</span>
                    </li>
                </ul>
            </section>
        </div>

        <CoachPayModal v-if="money && payOptions" :show="paying" :coach="coach" :balance="money.balance" :range="range" :options="payOptions" @close="paying = false" />
        <CoachAdjustmentModal v-if="money" :show="adjusting" :coach-id="coach.id" @close="adjusting = false" />
        <ConfirmModal :show="deleting !== null" :message="t('are_you_sure')" :busy="deletingBusy" @confirm="destroyAdjustment" @cancel="deleting = null" />
    </AuthenticatedLayout>
</template>
