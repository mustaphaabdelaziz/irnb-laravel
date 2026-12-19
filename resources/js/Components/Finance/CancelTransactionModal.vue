<script setup>
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import InputError from '@/Components/InputError.vue';
import TextInput from '@/Components/TextInput.vue';
import DangerButton from '@/Components/DangerButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import { router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import { useFinanceAccountLabel } from '@/Composables/useFinanceAccountLabel';
import { useStatusLabel } from '@/Composables/useStatusLabel';
import { paymentMethodOptions } from '@/lib/statusLabels';

// Cancelling replaces deleting (spec 2026-12-16): a reason, and optionally
// the corrected transaction. A player payment's copy is entered here; any
// other copy opens the full form (transactions.correct).
const props = defineProps({
    show: { type: Boolean, default: false },
    transaction: { type: Object, default: null },
    ids: { type: Array, default: null },
    financeAccounts: { type: Array, default: () => [] },
});
const emit = defineEmits(['close', 'done']);
const { t } = useI18n();
const { can } = useCan();
const { accountLabel } = useFinanceAccountLabel();
const { statusLabel } = useStatusLabel();

const isBulk = computed(() => Array.isArray(props.ids));
const playerPayment = computed(() => !isBulk.value && !!props.transaction?.is_player_payment);
// A payment order, equipment lot or coach payment points at the row: the server refuses a copy.
const copyLocked = computed(() => !isBulk.value && !!props.transaction?.copy_locked);
// Flag from the server (spec 2026-12-18, P5): cancelling this row also cancels its group's change.
const cancelsChange = computed(() => !isBulk.value && !!props.transaction?.cancels_change);
// The row is itself a live, unsettled change line: its cash leaves the caisse with no give-back.
const cancelsChangeDirect = computed(() => !isBulk.value && !!props.transaction?.cancels_change_direct);
// The open change the row takes along, when the page sent it: the correction can set it again (owner 2026-12-19).
const carriesChange = computed(() => !isBulk.value && props.transaction?.change_amount !== null && props.transaction?.change_amount !== undefined);
const canCopy = computed(() => !isBulk.value && !copyLocked.value && can('transactions', 'add'));
// The transaction form's methods, plus the original's own if it is outside them.
const methods = computed(() => paymentMethodOptions(props.transaction?.payment_method));

// Per-instance prefix so the label/field ids stay unique on the page.
const uid = Math.random().toString(36).slice(2, 8);
const reasonId = `cancel-reason-${uid}`;
const amountId = `cancel-amount-${uid}`;
const changeId = `cancel-change-${uid}`;
const methodId = `cancel-method-${uid}`;
const accountId = `cancel-account-${uid}`;
const descriptionId = `cancel-description-${uid}`;

const form = useForm({ reason: '', with_copy: false, amount: '', change_amount: '', payment_method: 'cash', finance_account_id: '', description: '' });

// Set every field explicitly: after a successful submit Inertia makes the
// submitted data the form's defaults, so reset() would restore the previous
// transaction's reason and copy choice.
watch(() => props.show, (open) => {
    if (!open) return;
    form.clearErrors();
    form.reason = '';
    form.with_copy = false;
    form.amount = props.transaction ? props.transaction.amount : '';
    form.change_amount = carriesChange.value ? props.transaction.change_amount : '';
    form.payment_method = props.transaction ? (props.transaction.payment_method || 'cash') : 'cash';
    form.finance_account_id = props.transaction ? (props.transaction.finance_account_id || '') : '';
    form.description = props.transaction ? (props.transaction.description || '') : '';
});

const close = () => emit('close');
const done = { preserveScroll: true, onSuccess: () => { emit('done'); close(); } };

function submit() {
    if (isBulk.value) {
        form.transform((d) => ({ ids: props.ids, reason: d.reason })).post(route('transactions.bulkCancel'), done);
        return;
    }
    const id = props.transaction.id;
    if (playerPayment.value) {
        form.transform((d) => (d.with_copy
            ? { reason: d.reason, with_copy: true, amount: d.amount, change_amount: carriesChange.value ? d.change_amount : null, payment_method: d.payment_method, finance_account_id: d.finance_account_id || null, description: d.description }
            : { reason: d.reason }))
            .post(route('players.transactions.cancel', [props.transaction.related_entity_id, id]), done);
        return;
    }
    if (form.with_copy) {
        // The full form, pre-filled; the cancel happens when it is saved.
        router.get(route('transactions.correct', { transaction: id, reason: form.reason }));
        return;
    }
    form.transform((d) => ({ reason: d.reason })).post(route('transactions.cancel', id), done);
}
</script>

<template>
    <Modal :show="show" max-width="md" @close="close">
        <form class="p-6" data-help="tx-cancel-modal" @submit.prevent="submit">
            <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">
                {{ isBulk ? t('tx.cancel_bulk_title', { count: ids.length }) : t('tx.cancel_title') }}
            </h3>
            <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('tx.cancel_hint') }}</p>

            <div class="mt-4 space-y-4">
                <div>
                    <InputLabel :value="t('tx.cancel_reason')" :for="reasonId" />
                    <textarea :id="reasonId" v-model="form.reason" rows="2" maxlength="500" required data-help="tx-cancel-reason"
                        class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700" />
                    <InputError :message="form.errors.reason" class="mt-1" />
                    <!-- The last payment of a hand-over that left change: the change goes too (a correction keeps it). -->
                    <p v-if="cancelsChange && !form.with_copy" class="mt-1 text-xs text-amber-700 dark:text-amber-300" data-help="tx-cancel-change-hint">{{ t('change.cancel_hint') }}</p>
                    <p v-if="cancelsChangeDirect" class="mt-1 text-xs text-amber-700 dark:text-amber-300" data-help="tx-cancel-change-direct-hint">{{ t('change.cancel_direct_hint') }}</p>
                </div>

                <label v-if="canCopy" class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300" data-help="tx-cancel-with-copy">
                    <input v-model="form.with_copy" type="checkbox" class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-700" />
                    {{ t('tx.cancel_with_copy') }}
                </label>
                <p v-else-if="copyLocked" class="text-xs text-slate-500 dark:text-slate-400" data-help="tx-cancel-copy-locked">{{ t('tx.cancel_copy_locked') }}</p>
                <InputError :message="form.errors.with_copy" />

                <template v-if="playerPayment && form.with_copy">
                    <div>
                        <InputLabel :value="t('amount')" :for="amountId" />
                        <TextInput :id="amountId" v-model="form.amount" type="number" step="0.01" min="0.01" class="mt-1 w-full" required />
                        <InputError :message="form.errors.amount" class="mt-1" />
                    </div>
                    <div v-if="carriesChange">
                        <InputLabel :value="t('change.edit_amount')" :for="changeId" />
                        <TextInput :id="changeId" v-model="form.change_amount" type="number" step="0.01" min="0" class="mt-1 w-full" required />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('change.edit_hint') }}</p>
                        <InputError :message="form.errors.change_amount" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('payment_method')" :for="methodId" />
                        <select :id="methodId" v-model="form.payment_method" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700">
                            <option v-for="method in methods" :key="method" :value="method">{{ statusLabel('payment_method', method) }}</option>
                        </select>
                    </div>
                    <div v-if="financeAccounts.length">
                        <InputLabel :value="t('destination_register')" :for="accountId" />
                        <select :id="accountId" v-model="form.finance_account_id" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700">
                            <option v-for="account in financeAccounts" :key="account.id" :value="account.id">{{ accountLabel(account) }}</option>
                        </select>
                        <InputError :message="form.errors.finance_account_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('description')" :for="descriptionId" />
                        <textarea :id="descriptionId" v-model="form.description" rows="2" class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700" />
                    </div>
                </template>
            </div>

            <div class="mt-6 flex justify-end gap-3">
                <SecondaryButton type="button" @click="close">{{ t('back') }}</SecondaryButton>
                <DangerButton :disabled="form.processing || !form.reason.trim()" data-help="tx-cancel-confirm">
                    {{ form.with_copy && !playerPayment ? t('tx.cancel_continue') : t('tx.cancel_confirm') }}
                </DangerButton>
            </div>
        </form>
    </Modal>
</template>
