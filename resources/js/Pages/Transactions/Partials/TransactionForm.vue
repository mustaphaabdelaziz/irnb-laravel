<script setup>
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import SearchableSelect from '@/Components/SearchableSelect.vue';
import { Link, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useFinanceAccountLabel } from '@/Composables/useFinanceAccountLabel';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { localToday } from '@/lib/localDate';
import { transactionPayload } from '@/lib/transactionPayload';

const { t } = useI18n();
const props = defineProps({
    transaction: { type: Object, default: null },
    financeCategories: { type: Array, default: () => [] },
    financeAccounts: { type: Array, default: () => [] },
    players: { type: Array, default: () => [] },
    clubCcp: { type: Object, default: null },
    defaultFinanceAccountId: { type: Number, default: null },
    lockedAccount: { type: Object, default: null },
    suppliers: { type: Array, default: () => [] },
    boardMeetings: { type: Array, default: () => [] },
    // A coach payment counts through this expense: its amount and type cannot change.
    coachLocked: { type: Boolean, default: false },
    // A payment order or an equipment lot points at it: amount, type and category cannot change.
    moneyLock: { type: String, default: null },
    supplierLocked: { type: Boolean, default: false },
    // A player payment: its type and category cannot change (its amount still can).
    playerPayment: { type: Boolean, default: false },
    // Set on the Correct page: the form saves as «cancel the original + record this».
    cancelReason: { type: String, default: null },
});

const isEdit = !!props.transaction;
const isCorrect = props.cancelReason !== null;
const typeLocked = computed(() => props.coachLocked || !!props.moneyLock || props.playerPayment);
const categoryLocked = computed(() => !!props.moneyLock || props.playerPayment);
const amountLocked = computed(() => props.coachLocked || !!props.moneyLock);
// A change line (spec 2026-12-18, P5) also keeps its caisse, method, player and date:
// the change ledger pairs it, and the server ignores those fields.
const changeLocked = computed(() => props.moneyLock === 'change');
const lockHint = computed(() => ({ payment_order: 'tx.locked_by_payment_order', equipment: 'tx.locked_by_equipment', service: 'tx.locked_by_service', change: 'tx.locked_by_change' })[props.moneyLock] || null);

// Today on the user's clock: toISOString() is UTC, a day behind before 1 AM in Algeria.
const today = localToday;

const form = useForm({
    // An untitled (legacy/automatic) transaction pre-fills its generated label.
    title: props.transaction?.title || props.transaction?.display_title || '',
    transaction_type: props.transaction?.transaction_type || 'income',
    finance_category_id: props.transaction?.finance_category_id || '',
    amount: props.transaction?.amount || '',
    transaction_date: props.transaction?.transaction_date ? String(props.transaction.transaction_date).slice(0, 10) : today(),
    description: props.transaction?.description || '',
    payment_method: props.transaction?.payment_method || 'cash',
    payment_account: props.transaction?.payment_account || '',
    payment_ccp_key: props.transaction?.payment_ccp_key || '',
    payment_bank_name: props.transaction?.payment_bank_name || '',
    payment_holder: props.transaction?.payment_holder || '',
    payment_reference: props.transaction?.payment_reference || '',
    supplier_id: props.transaction?.supplier_id || '',
    invoice_number: props.transaction?.invoice_number || '',
    invoice_date: props.transaction?.invoice_date ? String(props.transaction.invoice_date).slice(0, 10) : '',
    cheque_date: props.transaction?.cheque_date ? String(props.transaction.cheque_date).slice(0, 10) : '',
    board_meeting_id: props.transaction?.board_meeting_id || '',
    // The resolver's caisse (TransactionController::formOptions), never the Fonds Initial.
    finance_account_id: props.transaction?.finance_account_id || props.defaultFinanceAccountId || '',
    status: props.transaction?.status || 'Paid',
    related_entity_id: props.transaction?.related_entity_type === 'Player' ? (props.transaction?.related_entity_id || '') : '',
    receipt: null,
    // Only sent on the Correct page (see transactionPayload).
    reason: props.cancelReason ?? '',
});

const categoryOptions = computed(() => props.financeCategories.filter((c) => c.type === form.transaction_type));
// Name first; membership ID, category and birth year tell two people with the
// same name apart. keywords lets the full name (father's name) match too.
const playerOptions = computed(() => props.players.map((p) => ({
    value: p.id,
    label: p.name,
    description: [p.membership_id, p.category, p.birth_year].filter(Boolean).join(' · '),
    keywords: p.fullname,
})));
const legacyMethod = ['cash', 'bank', 'ccp', 'baridimob', 'cheque', 'other'].includes(props.transaction?.payment_method) ? null : (props.transaction?.payment_method || null);
const supplierOptions = computed(() => props.suppliers.map((s) => ({ value: s.id, label: s.name, description: s.rib || '' })));
const meetingLabel = (m) => [m.pv_number, m.title, String(m.meeting_date).slice(0, 10)].filter(Boolean).join(' · ');
const selectedPlayer = computed(() => props.players.find((p) => String(p.id) === String(form.related_entity_id)) || null);
const { formatMoney } = useFormatMoney();
const { accountLabel } = useFinanceAccountLabel();

watch(() => form.related_entity_id, (playerId) => {
    const player = props.players.find((item) => String(item.id) === String(playerId));
    if (player?.default_finance_account_id) {
        form.finance_account_id = player.default_finance_account_id;
    }
});

// reset category when the type flips and the selection no longer matches
function onTypeChange() {
    const stillValid = categoryOptions.value.some((c) => String(c.id) === String(form.finance_category_id));
    if (!stillValid) form.finance_category_id = '';
}

function useClubCcp() {
    if (!props.clubCcp) return;
    form.payment_account = props.clubCcp.accountNumber || props.clubCcp.account_number || '';
    form.payment_ccp_key = props.clubCcp.key || '';
    form.payment_holder = props.clubCcp.holder || '';
}

function submit() {
    form.transform((data) => transactionPayload(data, { isEdit, isCorrect })).post(
        isCorrect ? route('transactions.cancel', props.transaction.id)
            : isEdit ? route('transactions.update', props.transaction.id)
                : route('transactions.store'),
        { forceFormData: true },
    );
}
</script>

<template>
    <form @submit.prevent="submit" class="mx-auto max-w-2xl space-y-6">
        <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800 space-y-4">
            <div v-if="isCorrect" data-help="txf-cancel-reason">
                <InputLabel :value="t('tx.cancel_reason')" />
                <textarea v-model="form.reason" rows="2" maxlength="500" required class="mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700" />
                <InputError :message="form.errors.reason" class="mt-1" />
            </div>

            <div data-help="txf-title">
                <InputLabel :value="t('title')" />
                <TextInput v-model="form.title" class="mt-1 w-full" maxlength="150" required :placeholder="t('transaction_title_placeholder')" />
                <InputError :message="form.errors.title" class="mt-1" />
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div data-help="txf-type">
                    <InputLabel :value="t('type')" />
                    <select v-model="form.transaction_type" @change="onTypeChange" :disabled="typeLocked" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm disabled:opacity-50" required>
                        <option value="income">{{ t('income') }}</option>
                        <option value="expense">{{ t('expense') }}</option>
                    </select>
                    <InputError :message="form.errors.transaction_type" class="mt-1" />
                </div>
                <div data-help="txf-category">
                    <InputLabel :value="t('category')" />
                    <select v-model="form.finance_category_id" :disabled="categoryLocked" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm disabled:opacity-50" required>
                        <option value="" disabled>-</option>
                        <option v-for="c in categoryOptions" :key="c.id" :value="c.id">{{ c.localized_name || c.name }}</option>
                    </select>
                    <InputError :message="form.errors.finance_category_id" class="mt-1" />
                </div>
            </div>
            <p v-if="playerPayment" class="-mt-2 text-xs text-amber-700 dark:text-amber-300">{{ t('tx.locked_player_payment') }}</p>

            <div class="grid gap-4 sm:grid-cols-2">
                <div data-help="txf-amount">
                    <InputLabel :value="t('amount')" />
                    <TextInput v-model="form.amount" type="number" step="0.01" min="0" :disabled="amountLocked" class="mt-1 w-full" required />
                    <InputError :message="form.errors.amount" class="mt-1" />
                    <p v-if="coachLocked" class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ t('coach.locked_by_payment') }}</p>
                    <p v-else-if="lockHint" class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ t(lockHint) }}</p>
                </div>
                <div data-help="txf-date">
                    <InputLabel :value="t('date')" />
                    <TextInput v-model="form.transaction_date" type="date" :disabled="changeLocked" class="mt-1 w-full disabled:opacity-50" required />
                    <InputError :message="form.errors.transaction_date" class="mt-1" />
                </div>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                <div data-help="txf-caisse">
                    <InputLabel :value="form.transaction_type === 'income' ? t('destination_register') : t('source_register')" />
                    <select v-model="form.finance_account_id" :disabled="changeLocked" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm disabled:opacity-50" required>
                        <option value="" disabled>{{ t('select_cash_register') }}</option>
                        <!-- Booked on an account the pickers hide (Fonds Initial, inactive caisse): shown, not choosable. -->
                        <option v-if="lockedAccount" :value="lockedAccount.id" disabled>{{ accountLabel(lockedAccount) }}</option>
                        <option v-for="account in financeAccounts" :key="account.id" :value="account.id">
                            {{ accountLabel(account) }}
                        </option>
                    </select>
                    <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">
                        {{ form.transaction_type === 'income' ? t('income_register_hint') : t('expense_register_hint') }}
                    </p>
                    <InputError :message="form.errors.finance_account_id" class="mt-1" />
                </div>
                <div data-help="txf-method">
                    <InputLabel :value="t('payment_method')" />
                    <select v-model="form.payment_method" :disabled="changeLocked" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm disabled:opacity-50">
                        <option value="cash">{{ t('cash') }}</option>
                        <option value="bank">{{ t('bank_transfer') }}</option>
                        <option value="ccp">CCP</option>
                        <option value="baridimob">BaridiMob</option>
                        <option value="cheque">{{ t('cheque') }}</option>
                        <option value="other">{{ t('other') }}</option>
                        <option v-if="legacyMethod" :value="legacyMethod">{{ legacyMethod }}</option>
                    </select>
                </div>
                <div>
                    <InputLabel :value="t('status')" />
                    <select v-model="form.status" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm">
                        <option value="Paid">{{ t('paid') }}</option>
                        <option value="Partial">{{ t('partial') }}</option>
                        <option value="Unpaid">{{ t('unpaid') }}</option>
                        <option value="Exempt">{{ t('exempt') }}</option>
                    </select>
                    <InputError :message="form.errors.status" class="mt-1" />
                </div>
            </div>

            <!-- CCP details -->
            <div v-if="form.payment_method === 'ccp'" class="rounded-xl bg-slate-50 dark:bg-slate-950 p-4 space-y-3">
                <div class="flex items-center justify-between">
                    <p class="text-sm font-semibold text-slate-600 dark:text-slate-300">{{ t('ccp_details') }}</p>
                    <button v-if="clubCcp" type="button" @click="useClubCcp" class="text-xs font-medium text-primary-600 hover:underline dark:text-primary-300">{{ t('use_club_ccp') }}</button>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    <div><InputLabel :value="t('ccp_number')" /><TextInput v-model="form.payment_account" class="mt-1 w-full" /></div>
                    <div><InputLabel :value="t('ccp_key')" /><TextInput v-model="form.payment_ccp_key" class="mt-1 w-full" /></div>
                    <div><InputLabel :value="t('holder')" /><TextInput v-model="form.payment_holder" class="mt-1 w-full" /></div>
                </div>
            </div>

            <!-- Bank details -->
            <div v-if="form.payment_method === 'bank'" class="rounded-xl bg-slate-50 dark:bg-slate-950 p-4 space-y-3">
                <p class="text-sm font-semibold text-slate-600 dark:text-slate-300">{{ t('bank_details') }}</p>
                <div class="grid gap-3 sm:grid-cols-2">
                    <div><InputLabel :value="t('bank_name')" /><TextInput v-model="form.payment_bank_name" class="mt-1 w-full" /></div>
                    <div><InputLabel :value="t('account_number')" /><TextInput v-model="form.payment_account" class="mt-1 w-full" /></div>
                    <div><InputLabel :value="t('holder')" /><TextInput v-model="form.payment_holder" class="mt-1 w-full" /></div>
                    <div><InputLabel :value="t('reference')" /><TextInput v-model="form.payment_reference" class="mt-1 w-full" /></div>
                </div>
            </div>

            <!-- Cheque details: the number is the payment reference -->
            <div v-if="form.payment_method === 'cheque'" class="rounded-xl bg-slate-50 dark:bg-slate-950 p-4">
                <p class="mb-3 text-sm font-semibold text-slate-600 dark:text-slate-300">{{ t('tx.cheque_details') }}</p>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div><InputLabel :value="t('tx.cheque_number')" /><TextInput v-model="form.payment_reference" dir="ltr" class="mt-1 w-full" /></div>
                    <div><InputLabel :value="t('tx.cheque_date')" /><TextInput v-model="form.cheque_date" type="date" class="mt-1 w-full" /><InputError :message="form.errors.cheque_date" class="mt-1" /></div>
                </div>
            </div>

            <!-- Expense paperwork: who was paid, their invoice, the meeting that approved it -->
            <div v-if="form.transaction_type === 'expense'" class="grid grid-cols-1 gap-4 sm:grid-cols-2" data-help="txf-paperwork">
                <div class="sm:col-span-2">
                    <InputLabel :value="t('tx.supplier')" />
                    <SearchableSelect v-model="form.supplier_id" :options="supplierOptions" :placeholder="t('tx.supplier_placeholder')" :disabled="supplierLocked" />
                    <p v-if="supplierLocked" class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ t('tx.locked_by_service') }}</p>
                    <InputError :message="form.errors.supplier_id" class="mt-1" />
                </div>
                <div><InputLabel :value="t('tx.invoice_number')" /><TextInput v-model="form.invoice_number" dir="ltr" class="mt-1 w-full" /><InputError :message="form.errors.invoice_number" class="mt-1" /></div>
                <div><InputLabel :value="t('tx.invoice_date')" /><TextInput v-model="form.invoice_date" type="date" class="mt-1 w-full" /><InputError :message="form.errors.invoice_date" class="mt-1" /></div>
                <div class="sm:col-span-2">
                    <InputLabel :value="t('tx.board_meeting')" />
                    <select v-model="form.board_meeting_id" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm">
                        <option value="">—</option>
                        <option v-for="m in boardMeetings" :key="m.id" :value="m.id">{{ meetingLabel(m) }}</option>
                    </select>
                    <InputError :message="form.errors.board_meeting_id" class="mt-1" />
                </div>
            </div>

            <div v-if="players.length && (!transaction?.related_entity_type || transaction.related_entity_type === 'Player')" data-help="txf-player">
                <InputLabel :value="t('player')" />
                <SearchableSelect v-model="form.related_entity_id" :options="playerOptions" :placeholder="t('search_player')" :disabled="changeLocked" />
                <p v-if="changeLocked" class="mt-1 text-xs text-amber-700 dark:text-amber-300">{{ t(lockHint) }}</p>
                <!-- Confirms the right person before saving: photo, IDs, category, debt. -->
                <div v-if="selectedPlayer" class="mt-2 flex items-center gap-3 rounded-xl bg-slate-50 p-3 ring-1 ring-slate-200 dark:bg-slate-950 dark:ring-slate-800">
                    <img v-if="selectedPlayer.picture_url" :src="selectedPlayer.picture_url" alt="" class="h-12 w-12 shrink-0 rounded-full object-cover" />
                    <span v-else class="flex h-12 w-12 shrink-0 items-center justify-center rounded-full bg-primary-100 text-lg font-bold text-primary-700 dark:bg-primary-500/20 dark:text-primary-300">{{ selectedPlayer.name.charAt(0) }}</span>
                    <div class="min-w-0 flex-1 text-sm">
                        <p class="truncate font-semibold text-slate-900 dark:text-slate-100">{{ selectedPlayer.fullname || selectedPlayer.name }}</p>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            <span class="font-mono">{{ selectedPlayer.membership_id }}</span>
                            <span v-if="selectedPlayer.category"> · {{ selectedPlayer.category }}</span>
                            <span v-if="selectedPlayer.birth_year"> · {{ t('born_in') }} {{ selectedPlayer.birth_year }}</span>
                        </p>
                        <p v-if="selectedPlayer.branches?.length" class="truncate text-xs text-slate-500 dark:text-slate-400">{{ selectedPlayer.branches.join(', ') }}</p>
                    </div>
                    <div class="shrink-0 text-end text-xs">
                        <p class="text-slate-500 dark:text-slate-400">{{ t('outstanding_debt') }}</p>
                        <p class="font-semibold" :class="selectedPlayer.outstanding_debt > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-emerald-600 dark:text-emerald-400'">{{ formatMoney(selectedPlayer.outstanding_debt) }}</p>
                        <a :href="route('players.show', { player: selectedPlayer.id, tab: 'money' })" target="_blank" class="text-primary-600 hover:underline dark:text-primary-300">{{ t('view_player') }} ↗</a>
                    </div>
                </div>
                <InputError :message="form.errors.related_entity_id" class="mt-1" />
            </div>

            <div>
                <InputLabel :value="t('description')" />
                <textarea v-model="form.description" rows="3" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm" />
                <InputError :message="form.errors.description" class="mt-1" />
            </div>

            <div>
                <InputLabel :value="t('receipt')" />
                <div v-if="transaction?.receipt_url" class="mb-2">
                    <a :href="transaction.receipt_url" target="_blank" class="text-sm font-medium text-primary-600 hover:underline dark:text-primary-300">{{ t('view') }} ↗</a>
                </div>
                <input type="file" accept="image/*,application/pdf" @change="form.receipt = $event.target.files[0]"
                    class="w-full text-sm text-slate-600 dark:text-slate-300 file:me-4 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:text-sm file:font-medium file:text-primary-700 hover:file:bg-primary-100 dark:file:bg-primary-500/10 dark:file:text-primary-300 dark:hover:file:bg-primary-500/15" />
                <InputError :message="form.errors.receipt" class="mt-1" />
            </div>
        </div>

        <div class="flex items-center justify-end gap-3">
            <!-- Correct page: back to the transaction being corrected. -->
            <Link :href="isCorrect ? route('transactions.show', transaction.id) : route('transactions.index')"><SecondaryButton type="button">{{ t('cancel') }}</SecondaryButton></Link>
            <PrimaryButton :disabled="form.processing" data-help="txf-save">{{ isCorrect ? t('tx.correct_save') : isEdit ? t('save_changes') : t('save') }}</PrimaryButton>
        </div>
    </form>
</template>
