<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import InputError from '@/Components/InputError.vue';
import Modal from '@/Components/Modal.vue';
import { statusLabel } from '@/lib/statusLabels.js';

const props = defineProps({
    show: { type: Boolean, default: false },
    service: { type: Object, required: true }, // { id, name, finance_category_id }
    balance: { type: String, default: '0.00' },
    range: { type: Object, required: true }, // { from, to }
    options: { type: Object, required: true }, // { accounts: [{id, label}], methods: [], categories: [{id, name}], canPaymentOrder }
});
const emit = defineEmits(['close']);
const { t } = useI18n();
const input = 'mt-1 block w-full rounded-lg border-slate-300 text-sm shadow-sm dark:border-slate-700 dark:bg-slate-900';

const today = () => new Date().toLocaleDateString('en-CA');
const blank = () => ({
    payment_date: today(),
    amount: Number(props.balance) > 0 ? props.balance : '',
    period_from: props.range.from,
    period_to: props.range.to,
    // The service's default category (D10), still changeable.
    finance_category_id: props.service.finance_category_id ?? (props.options.categories.length === 1 ? props.options.categories[0].id : ''),
    method: 'expense',
    finance_account_id: props.options.accounts.length === 1 ? props.options.accounts[0].id : '',
    payment_method: 'cash',
    invoice_number: '',
    invoice_date: '',
    receipt: null,
    note: '',
});
const form = useForm(blank());
// A new key empties the file input each time the dialog opens.
const opened = ref(0);
watch(() => props.show, (open) => {
    if (!open) return;
    opened.value += 1;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
});

const expense = computed(() => form.method === 'expense');
// A scan goes with a direct expense only: switching method drops it and empties the file input.
watch(() => form.method, () => {
    form.receipt = null;
    opened.value += 1;
});
// More than is owed is allowed: the rest stays as an advance (D6).
const overpays = computed(() => Number(form.amount || 0) > Math.max(0, Number(props.balance)));

function pick(event) {
    form.receipt = event.target.files?.[0] ?? null;
}

function submit() {
    form.transform((d) => {
        const data = { ...d };
        // The scan goes with a direct expense only.
        if (!expense.value || !d.receipt) delete data.receipt;
        if (!expense.value) {
            data.finance_account_id = d.finance_account_id || null;
            data.payment_method = d.payment_method || null;
        }
        return data;
    }).post(route('services.payments.store', props.service.id), { preserveScroll: true, onSuccess: () => emit('close') });
}
</script>

<template>
    <Modal :show="show" max-width="xl" @close="emit('close')">
        <form class="space-y-4 p-4 sm:p-6" @submit.prevent="submit">
            <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('svc.pay_form.title', { name: service.name }) }}</h2>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label class="text-sm text-slate-700 dark:text-slate-300" data-help="svc-pay-amount">{{ t('svc.money.amount') }}
                    <input v-model="form.amount" type="number" step="0.01" min="0" dir="ltr" :class="input" />
                    <InputError :message="form.errors.amount" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.date') }}
                    <input v-model="form.payment_date" type="date" :class="input" />
                    <InputError :message="form.errors.payment_date" class="mt-1" />
                </label>
            </div>
            <p v-if="overpays" class="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300">{{ t('svc.pay_form.advance_hint') }}</p>

            <fieldset class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <legend class="mb-1 text-sm font-medium text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.period') }}</legend>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.from') }}
                    <input v-model="form.period_from" type="date" :class="input" />
                    <InputError :message="form.errors.period_from" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.to') }}
                    <input v-model="form.period_to" type="date" :class="input" />
                    <InputError :message="form.errors.period_to" class="mt-1" />
                </label>
            </fieldset>

            <label class="block text-sm text-slate-700 dark:text-slate-300" data-help="svc-pay-category">{{ t('svc.finance_category') }}
                <select v-model="form.finance_category_id" :class="input">
                    <option value="">—</option>
                    <option v-for="c in options.categories" :key="c.id" :value="c.id">{{ c.name }}</option>
                </select>
                <InputError :message="form.errors.finance_category_id" class="mt-1" />
            </label>

            <fieldset class="space-y-2" data-help="svc-pay-method">
                <legend class="text-sm font-medium text-slate-700 dark:text-slate-300">{{ t('svc.money.method') }}</legend>
                <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300"><input v-model="form.method" type="radio" value="expense" /> {{ t('svc.method.expense') }}</label>
                <label v-if="options.canPaymentOrder" class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300"><input v-model="form.method" type="radio" value="payment_order" /> {{ t('svc.method.payment_order') }}</label>
                <InputError :message="form.errors.method" class="mt-1" />
            </fieldset>

            <div v-if="expense" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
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
            <p v-else class="text-xs text-slate-500 dark:text-slate-400">{{ t('svc.pay_form.order_hint') }}</p>

            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2" data-help="svc-pay-invoice">
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.invoice_number') }}
                    <input v-model="form.invoice_number" type="text" maxlength="100" dir="auto" :class="input" />
                    <InputError :message="form.errors.invoice_number" class="mt-1" />
                </label>
                <label class="text-sm text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.invoice_date') }}
                    <input v-model="form.invoice_date" type="date" :class="input" />
                    <InputError :message="form.errors.invoice_date" class="mt-1" />
                </label>
                <label v-if="expense" class="text-sm text-slate-700 sm:col-span-2 dark:text-slate-300">{{ t('svc.pay_form.receipt') }}
                    <input :key="opened" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" class="mt-1 block w-full min-w-0 text-sm text-slate-600 file:me-3 file:rounded-lg file:border-0 file:bg-slate-100 file:px-3 file:py-1.5 file:text-sm dark:text-slate-300 dark:file:bg-slate-800 dark:file:text-slate-200" @change="pick" />
                    <InputError :message="form.errors.receipt" class="mt-1" />
                </label>
            </div>

            <label class="block text-sm text-slate-700 dark:text-slate-300">{{ t('svc.pay_form.note') }}
                <input v-model="form.note" type="text" maxlength="500" :class="input" />
                <InputError :message="form.errors.note" class="mt-1" />
            </label>

            <div class="flex flex-wrap justify-end gap-2">
                <button type="button" class="rounded-lg px-4 py-2 text-sm text-slate-700 ring-1 ring-slate-300 dark:text-slate-200 dark:ring-slate-700" @click="emit('close')">{{ t('cancel') }}</button>
                <button type="submit" data-help="svc-pay-submit" :disabled="form.processing" class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-50">{{ t('svc.pay_form.submit') }}</button>
            </div>
        </form>
    </Modal>
</template>
