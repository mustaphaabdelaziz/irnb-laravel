<script setup>
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import { statusLabel } from '@/lib/statusLabels.js';
import { useFormatMoney } from '@/Composables/useFormatMoney';

const props = defineProps({
    show: { type: Boolean, default: false },
    coach: { type: Object, required: true }, // { id, name, withholding_rate }
    balance: { type: String, default: '0.00' },
    range: { type: Object, required: true }, // { from, to }
    options: { type: Object, required: true }, // { accounts: [{id, label}], methods: [], canPaymentOrder }
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const input = 'mt-1 w-full rounded-lg border-slate-300 text-sm shadow-sm dark:border-slate-700 dark:bg-slate-900';

const today = () => new Date().toLocaleDateString('en-CA');
const blank = () => ({
    payment_date: today(),
    gross: Number(props.balance) > 0 ? props.balance : '',
    withholding_rate: props.coach.withholding_rate ?? '0',
    period_from: props.range.from,
    period_to: props.range.to,
    note: '',
    method: 'expense',
    finance_account_id: props.options.accounts.length === 1 ? props.options.accounts[0].id : '',
    payment_method: 'cash',
});
const form = useForm(blank());
watch(() => props.show, (open) => {
    if (!open) return;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
});

// Same rule as the server (CoachPayments): integer cents, half up.
const cents = (v) => Math.round(Number(v || 0) * 100);
const withheld = computed(() => Math.floor((cents(form.gross) * Math.round(Number(form.withholding_rate || 0) * 100) + 5000) / 10000));
const net = computed(() => cents(form.gross) - withheld.value);
// The coach page's money format (useFormatMoney).
const { formatMoney } = useFormatMoney();
const fmt = (c) => formatMoney(c / 100);

function submit() {
    form.transform((d) => (d.method === 'expense' ? d : { ...d, finance_account_id: d.finance_account_id || null, payment_method: d.payment_method || null }))
        .post(route('coaches.payments.store', props.coach.id), { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :show="show" max-width="xl" @close="emit('close')">
        <form class="space-y-4 p-6" @submit.prevent="submit">
            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('coach.pay_form.title', { name: coach.name }) }}</h2>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.money.gross') }}
                    <input v-model="form.gross" type="number" step="0.01" min="0" dir="ltr" :class="input" />
                    <InputError :message="form.errors.gross" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.money.withholding_rate') }} (%)
                    <input v-model="form.withholding_rate" type="number" step="0.01" min="0" max="100" dir="ltr" :class="input" />
                    <InputError :message="form.errors.withholding_rate" class="mt-1" />
                </label>
            </div>
            <p class="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700 dark:bg-slate-800 dark:text-slate-200">
                {{ t('coach.money.withheld') }}: <b class="tabular-nums">{{ fmt(withheld) }}</b> ·
                {{ t('coach.money.net') }}: <b class="tabular-nums">{{ fmt(net) }}</b>
            </p>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.pay_form.date') }}
                    <input v-model="form.payment_date" type="date" :class="input" />
                    <InputError :message="form.errors.payment_date" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.page.from') }}
                    <input v-model="form.period_from" type="date" :class="input" />
                    <InputError :message="form.errors.period_from" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('coach.page.to') }}
                    <input v-model="form.period_to" type="date" :class="input" />
                    <InputError :message="form.errors.period_to" class="mt-1" />
                </label>
            </div>

            <fieldset class="space-y-2">
                <legend class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ t('coach.money.method') }}</legend>
                <label class="flex items-center gap-2 text-sm"><input v-model="form.method" type="radio" value="expense" /> {{ t('coach.method.expense') }}</label>
                <label v-if="options.canPaymentOrder" class="flex items-center gap-2 text-sm"><input v-model="form.method" type="radio" value="payment_order" /> {{ t('coach.method.payment_order') }}</label>
            </fieldset>

            <div v-if="form.method === 'expense'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('col.cash_register') }}
                    <select v-model="form.finance_account_id" :class="input">
                        <option value="">—</option>
                        <option v-for="a in options.accounts" :key="a.id" :value="a.id">{{ a.label }}</option>
                    </select>
                    <InputError :message="form.errors.finance_account_id" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('col.payment_method') }}
                    <select v-model="form.payment_method" :class="input">
                        <option v-for="m in options.methods" :key="m" :value="m">{{ statusLabel(t, 'payment_method', m) }}</option>
                    </select>
                    <InputError :message="form.errors.payment_method" class="mt-1" />
                </label>
            </div>
            <p v-else class="text-xs text-slate-500 dark:text-slate-400">{{ t('coach.pay_form.order_hint') }}</p>

            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('coach.pay_form.note') }}
                <input v-model="form.note" type="text" maxlength="500" :class="input" />
            </label>

            <div class="flex justify-end gap-2">
                <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-700 ring-1 ring-slate-300 dark:text-slate-200 dark:ring-slate-700" @click="emit('close')">{{ t('cancel') }}</button>
                <button type="submit" :disabled="form.processing" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">{{ t('coach.pay_form.submit') }}</button>
            </div>
        </form>
    </Modal>
</template>
