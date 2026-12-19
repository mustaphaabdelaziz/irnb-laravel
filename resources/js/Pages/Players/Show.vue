<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import Badge from '@/Components/Badge.vue';
import CancelTransactionModal from '@/Components/Finance/CancelTransactionModal.vue';
import ConfirmModal from '@/Components/ConfirmModal.vue';
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import RentalTypeBadge from '@/Components/RentalTypeBadge.vue';
import Icon from '@/Components/Icon.vue';
import IconButton from '@/Components/IconButton.vue';
import PlayerFieldRow from '@/Components/PlayerFieldRow.vue';
import { formatPhone } from '@/lib/phone';
import WhatsAppLink from '@/Components/WhatsAppLink.vue';
import RegistrationsSection from '@/Pages/Players/Partials/RegistrationsSection.vue';
import AcademicSection from '@/Pages/Players/Partials/AcademicSection.vue';
import AttendanceSection from '@/Pages/Players/Partials/AttendanceSection.vue';
import MatchesSection from '@/Pages/Players/Partials/MatchesSection.vue';
import HandoutsSection from '@/Pages/Players/Partials/HandoutsSection.vue';
import ChangeOwedCard from '@/Pages/Players/Partials/ChangeOwedCard.vue';
import FamilySection from '@/Pages/Players/Partials/FamilySection.vue';
import PlayerDocumentsCard from '@/Components/PlayerDocumentsCard.vue';
import BranchSwitch from '@/Components/Attendance/BranchSwitch.vue';
import { Head, Link, useForm, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useCurrency } from '@/Composables/useCurrency';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useFinanceAccountLabel } from '@/Composables/useFinanceAccountLabel';
import { ref, computed, watch } from 'vue';
import { useStatusLabel } from '@/Composables/useStatusLabel';
import { paymentMethodOptions, paymentStatusColor } from '@/lib/statusLabels';
import { statementSubs, syncTicked } from '@/lib/paymentsStatement';
import { useCan } from '@/Composables/useCan';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import { useIsPhone } from '@/Composables/useIsPhone';

const { t } = useI18n();
const isPhone = useIsPhone();
const { currencyLabel } = useCurrency();
const { statusLabel } = useStatusLabel();
const { formatMoney } = useFormatMoney();
const { can } = useCan();

const props = defineProps({
    player: Object,
    mainBranchId: { type: Number, default: null },
    playerGroups: { type: [Object, Array], default: () => ({}) }, // branch id => { id, name }: the training group today
    playerStatuses: { type: Array, default: () => [] },
    // Finance → view. Without it the server sends no debt, subscriptions,
    // payments or registers, and the page hides the whole money block.
    canSeeMoney: { type: Boolean, default: false },
    totalDebt: { type: Number, default: 0 },
    // What the club owes the player (change kept from a payment); null without the money block.
    changeOwed: { type: Object, default: null },
    transactions: { type: Array, default: () => [] },
    availableSubscriptions: { type: Array, default: () => [] },
    financeAccounts: { type: Array, default: () => [] },
    defaultFinanceAccountId: { type: [Number, String], default: '' },
    certificateThresholds: { type: Object, default: () => ({}) },
    currentSchoolYear: { type: Number, default: null },
    // Institutions for the academic section's pickers; [] for non-students.
    institutions: { type: Array, default: () => [] },
    // null when the viewer lacks documents/view (the server does not send it).
    documents: { type: Object, default: null },
    // Free items handed to the player; null without handouts/view.
    handouts: { type: Array, default: null },
    // Status names and colours for the attendance card; null without attendance/view.
    attendanceCodes: { type: Object, default: null },
});

// One documents tab per registration, main first. Below two, BranchSwitch shows nothing.
const documentTabs = computed(() => props.documents?.tabs ?? []);
const documentBranchId = ref(props.mainBranchId);

// One tab per registration: the page shows the chosen tab's ID, the main one first.
const registrationTabs = computed(() => (props.player.registrations ?? []).map((registration) => ({
    id: registration.branch_id,
    name: registration.branch?.localized_name || registration.branch?.name,
    logo_url: registration.branch?.logo_url,
})));
// The chosen tab falls back to the main branch when it is no longer in the list.
const shownBranchId = computed(() => (registrationTabs.value.some((tab) => tab.id === documentBranchId.value) ? documentBranchId.value : props.mainBranchId));
const shownMembershipId = computed(() => (props.player.registrations ?? [])
    .find((registration) => registration.branch_id === shownBranchId.value)?.membership_id
    || props.player.membership_id);

// The card asks which branch only when the player is active in several.
const cardRegistrations = computed(() => (props.player.registrations ?? []).filter((registration) => registration.status?.code !== 'left'));
const showCardPicker = ref(false);
const cardHref = (branchId) => route('players.card', branchId ? { player: props.player.id, branch: branchId } : props.player.id);
const documentBranches = computed(() => documentTabs.value.map((tab) => ({
    id: tab.branch_id,
    name: tab.left ? `${tab.branch_name} · ${t('doc_tab_left')}` : tab.branch_name,
    logo_url: tab.logo_url,
})));
const shownDocuments = computed(() => documentTabs.value.find((tab) => tab.branch_id === shownBranchId.value) ?? props.documents);

const subscriptions = computed(() => props.player?.player_subscriptions ?? []);

// Payments statement (كشف الدفعات): every subscription starts ticked; one
// print button sends the ticked ones (owner decision 2026-12-18). Same right
// as a single ticket: Transactions → view.
const canPrintStatement = computed(() => can('transactions', 'view'));
const subscriptionIds = computed(() => subscriptions.value.map((sub) => sub.id));
const statementTicked = ref([...subscriptionIds.value]);
watch(subscriptionIds, (ids, previous) => {
    statementTicked.value = syncTicked(statementTicked.value, previous ?? [], ids);
});
const statementIds = computed(() => statementSubs(statementTicked.value, subscriptionIds.value));
const allStatementTicked = computed(() => subscriptionIds.value.length > 0 && statementIds.value.length === subscriptionIds.value.length);
const statementHref = computed(() => (statementIds.value.length
    ? route('players.payments-statement', { player: props.player.id, subs: statementIds.value })
    : null));
function toggleStatementAll() {
    statementTicked.value = allStatementTicked.value ? [] : [...subscriptionIds.value];
}
function toggleStatement(id) {
    statementTicked.value = statementTicked.value.includes(id)
        ? statementTicked.value.filter((ticked) => ticked !== id)
        : [...statementTicked.value, id];
}
const transactions = computed(() => props.transactions ?? []);
const { accountLabel } = useFinanceAccountLabel();

// Only translate a known value — an unexpected gender string (legacy data,
// a future value the interface hasn't been taught yet) is shown as-is
// rather than silently rendered blank by an unmatched t() key.
const genderLabel = computed(() => {
    const g = (props.player?.gender || '').toLowerCase();

    return ['male', 'female'].includes(g) ? t(g) : props.player?.gender;
});

// Equipment the player holds or held. Assignments (work kit) and rentals are
// listed apart so a loan is never mistaken for kit given to work with.
const equipmentRentals = computed(() => [...(props.player?.equipment_rentals ?? [])]
    .sort((a, b) => String(b.checkout_date).localeCompare(String(a.checkout_date))));
const equipmentGroups = computed(() => [
    { key: 'assigned', label: t('equipment.assignments_tab'), rows: equipmentRentals.value.filter((r) => !r.return_date && r.type === 'assignment') },
    { key: 'rented', label: t('equipment.rentals_tab'), rows: equipmentRentals.value.filter((r) => !r.return_date && r.type !== 'assignment') },
    { key: 'returned', label: t('equipment.past_items'), rows: equipmentRentals.value.filter((r) => r.return_date) },
].filter((group) => group.rows.length));

// Manual/previous debts = obligation lines with no subscription plan attached.
const manualDebts = computed(() =>
    subscriptions.value.filter(s => !s.subscription_id && !s.subscription)
);

// Selectable in the payment form: the whole catalog (mandatory + optional, assigned
// or not) minus fully-paid ones. Exempt subs stay so they can be un-exempted.
const payableSubscriptions = computed(() =>
    props.availableSubscriptions.filter(s => parseFloat(s.remaining_amount ?? 0) > 0 || s.is_exempt)
);

// One picker lists both catalog subscriptions and still-owing manual debts. Each
// option carries a stable key so the form knows which id to send on submit.
const payableOptions = computed(() => [
    ...payableSubscriptions.value.map(s => ({
        key: `sub:${s.subscription_id}`,
        kind: 'sub',
        subscription_id: s.subscription_id,
        default_finance_account_id: s.default_finance_account_id,
        is_exempt: !!s.is_exempt,
        // An exempt one owes nothing until the Exempt box is cleared.
        due: s.is_exempt
            ? Math.max(0, parseFloat(s.amount_owed ?? 0) - parseFloat(s.amount_paid ?? 0))
            : parseFloat(s.remaining_amount ?? 0),
        text: `${s.name} (${s.year_label || t('subscription_kind_exceptional')})${s.is_mandatory ? '' : ' — ' + t('optional')} — ${t('remaining')}: ${formatMoney(s.remaining_amount)}`,
    })),
    ...manualDebts.value
        .filter(d => parseFloat(d.remaining_amount ?? 0) > 0)
        .map(d => ({
            key: `debt:${d.id}`,
            kind: 'debt',
            player_subscription_id: d.id,
            is_exempt: !!d.is_exempt,
            due: parseFloat(d.remaining_amount ?? 0),
            text: `${d.label || t('previous_debt')} (${d.year}) — ${t('remaining')}: ${formatMoney(d.remaining_amount)}`,
        })),
]);

const showDeleteModal = ref(false);
const showPaymentModal = ref(false);

const paymentForm = useForm({
    amount: '',
    payment_method: 'cash',
    finance_account_id: props.defaultFinanceAccountId || '',
    category: 'subscription',
    description: '',
    is_exempt: false,
    // What is paid beyond what is due: change owed to the player (default) or a donation.
    surplus_mode: 'change',
});

const round2 = (value) => Math.round(value * 100) / 100;

// Ticked obligations, in the order they were ticked: the amount pays them in that order.
const selectedPayableKeys = ref([]);
const selectedPayables = computed(() =>
    selectedPayableKeys.value.map(key => payableOptions.value.find(o => o.key === key)).filter(Boolean)
);
const selectedTotal = computed(() => round2(selectedPayables.value.reduce((sum, o) => sum + o.due, 0)));
const payOrder = (key) => selectedPayableKeys.value.indexOf(key) + 1;

function togglePayable(key) {
    const index = selectedPayableKeys.value.indexOf(key);
    if (index === -1) selectedPayableKeys.value.push(key);
    else selectedPayableKeys.value.splice(index, 1);
}

// Exempt only applies to catalog subscriptions here; manual-debt exemption is set
// on the debt itself. Ticked, it waives every selected subscription.
const canExempt = computed(() =>
    paymentForm.category === 'subscription'
    && selectedPayables.value.length > 0
    && selectedPayables.value.every(o => o.kind === 'sub')
);

// Hide the amount while Exempt is ticked — exemption records no payment.
const showAmountField = computed(() => !(canExempt.value && paymentForm.is_exempt));

// «دفع دين»: what the amount settles, in the server's order — the player's own
// unpaid obligations, oldest season first, then the order they were added.
const debtLines = computed(() => subscriptions.value
    .filter(s => parseFloat(s.remaining_amount ?? 0) > 0)
    .slice()
    .sort((a, b) => ((a.year ?? 0) - (b.year ?? 0)) || (a.id - b.id))
    .map(s => ({
        key: `debt-line:${s.id}`,
        due: parseFloat(s.remaining_amount ?? 0),
        text: `${s.subscription?.name || s.label || t('previous_debt')} (${s.subscription ? (s.subscription.year_label || t('subscription_kind_exceptional')) : s.year})`,
    })));
const debtTotal = computed(() => round2(debtLines.value.reduce((sum, o) => sum + o.due, 0)));

// The lines the amount pays: the ticked ones, or the debts for «دفع دين».
const allocatedLines = computed(() => {
    if (paymentForm.category === 'debt_payment') return debtLines.value;

    return paymentForm.category === 'subscription' ? selectedPayables.value : [];
});

// What each line gets from the amount typed: each in full before the next;
// anything above the total becomes a donation (as the server records it).
const allocation = computed(() => {
    let left = parseFloat(paymentForm.amount) || 0;
    const lines = {};
    for (const o of allocatedLines.value) {
        lines[o.key] = round2(Math.min(left, o.due));
        left = round2(left - lines[o.key]);
    }

    return { lines, extra: allocatedLines.value.length ? left : 0 };
});

watch(() => paymentForm.category, (category) => {
    if (category !== 'subscription') {
        selectedPayableKeys.value = [];
        paymentForm.is_exempt = false;
        paymentForm.finance_account_id = props.defaultFinanceAccountId || '';
    }
    // Propose the whole debt; the user lowers it for a part payment.
    if (category === 'debt_payment') {
        paymentForm.amount = debtTotal.value > 0 ? String(debtTotal.value) : '';
    }
});

// When the ticked set changes, propose its total and the register they all share
// (the one assigned to the subscription's single branch/category pair), else the default.
watch(selectedPayableKeys, () => {
    // Clearing the ticks on leaving «الاشتراك» must not wipe the other type's amount.
    if (paymentForm.category !== 'subscription') return;
    const picked = selectedPayables.value;
    const registers = [...new Set(picked.map(o => (o.kind === 'sub' ? o.default_finance_account_id : null) || ''))];

    paymentForm.is_exempt = picked.length > 0 && picked.every(o => o.is_exempt);
    paymentForm.amount = selectedTotal.value > 0 ? String(selectedTotal.value) : '';
    paymentForm.finance_account_id = registers.length === 1 && registers[0]
        ? registers[0]
        : (props.defaultFinanceAccountId || '');
}, { deep: true });

function submitPayment() {
    paymentForm
        .transform(data => ({
            ...data,
            payables: data.category === 'subscription'
                ? selectedPayables.value.map(o => (o.kind === 'sub'
                    ? { subscription_id: o.subscription_id }
                    : { player_subscription_id: o.player_subscription_id }))
                : [],
        }))
        .post(route('players.transactions.store', props.player.id), {
            onSuccess: () => {
                showPaymentModal.value = false;
                paymentForm.reset();
                selectedPayableKeys.value = [];
            },
        });
}

// --- Add a manual/previous debt (obligation with no subscription plan) ---
const showAddDebtModal = ref(false);
const debtForm = useForm({ label: '', amount_owed: '', year: new Date().getFullYear(), due_date: '', is_exempt: false });

function submitAddDebt() {
    debtForm.post(route('players.subscriptions.store', props.player.id), {
        preserveScroll: true,
        onSuccess: () => {
            showAddDebtModal.value = false;
            debtForm.reset();
        },
    });
}

// --- Assign one catalog subscription to this player, unpaid (no payment recorded) ---
const showAssignSubModal = ref(false);
const assignSubForm = useForm({ subscription_id: '', player_id: props.player.id });

// Catalog subscriptions open to the player that they are not on yet.
const assignableSubscriptions = computed(() =>
    props.availableSubscriptions.filter(s => !s.player_subscription_id)
);

function submitAssignSub() {
    assignSubForm.post(route('subscriptions.assignOne', assignSubForm.subscription_id), {
        preserveScroll: true,
        onSuccess: () => {
            showAssignSubModal.value = false;
            assignSubForm.reset('subscription_id');
        },
    });
}

function deletePlayer() {
    router.delete(route('players.destroy', props.player.id));
}

function paymentStatus(sub) {
    if (sub.is_exempt) return 'exempt';
    const remaining = parseFloat(sub.remaining_amount ?? 0);
    const paid = parseFloat(sub.amount_paid ?? 0);
    if (remaining <= 0) return 'paid';
    if (paid > 0) return 'partial';
    return 'unpaid';
}

// Edit a payment = archive the original + record a new one (handled server-side).
const showEditModal = ref(false);
const editingId = ref(null);
const editForm = useForm({ amount: '', change_amount: '', payment_method: 'cash', finance_account_id: '', description: '' });
// The row takes its hand-over's open change along: the pencil can set it again (owner 2026-12-19).
const editCarriesChange = ref(false);

function openEdit(tx) {
    // The payment form below writes player income: other rows use the transaction form.
    // A payment made with change owed (copy_locked) goes there too: its money is
    // locked, only its note changes (spec 2026-12-18, P5).
    if (!tx.is_player_payment || tx.copy_locked) {
        router.visit(route('transactions.edit', tx.id));
        return;
    }
    editingId.value = tx.id;
    // This line's payment, as everywhere a correction is typed. The change the
    // hand-over left has its own box; '' (no box) keeps it as it was.
    editForm.amount = tx.amount;
    editCarriesChange.value = tx.change_amount !== null && tx.change_amount !== undefined;
    editForm.change_amount = editCarriesChange.value ? tx.change_amount : '';
    editForm.payment_method = tx.payment_method || 'cash';
    editForm.finance_account_id = tx.finance_account_id || props.defaultFinanceAccountId || '';
    editForm.description = tx.description || '';
    editForm.clearErrors();
    showEditModal.value = true;
}

function submitEdit() {
    editForm.put(route('players.transactions.update', [props.player.id, editingId.value]), {
        preserveScroll: true,
        onSuccess: () => {
            showEditModal.value = false;
            editForm.reset();
            editingId.value = null;
        },
    });
}

// Remove = cancel with a reason (never delete); the correction may be entered at once.
const cancellingPayment = ref(null);
// Only a real player payment gets the inline correction; any other row linked
// to the player (an expense, a general income) opens the Correct page.
function askRemove(tx) {
    cancellingPayment.value = { ...tx, is_player_payment: !!tx.is_player_payment, related_entity_id: props.player.id };
}

// --- Edit / remove a subscription obligation line ---
const showSubEditModal = ref(false);
const editingSubId = ref(null);
const editingSubIsManual = ref(false);
const subForm = useForm({ label: '', year: '', amount_owed: '', is_exempt: false, due_date: '', discount_type: '', discount_value: '' });

function openSubEdit(sub) {
    editingSubId.value = sub.id;
    // Label and year are only editable on manual debts (no attached subscription plan).
    editingSubIsManual.value = !sub.subscription_id && !sub.subscription;
    subForm.label = sub.label || '';
    subForm.year = sub.subscription?.year || sub.year || '';
    subForm.amount_owed = sub.amount_owed;
    subForm.is_exempt = !!sub.is_exempt;
    subForm.due_date = sub.due_date ? String(sub.due_date).slice(0, 10) : '';
    subForm.discount_type = sub.discount_type || '';
    subForm.discount_value = sub.discount_value ?? '';
    subForm.clearErrors();
    showSubEditModal.value = true;
}

// Mirror the server's clamp so the previewed net matches what will be saved.
const subEditDiscount = computed(() => {
    const owed = parseFloat(subForm.amount_owed) || 0;
    const value = parseFloat(subForm.discount_value) || 0;
    if (!subForm.discount_type || value <= 0) return 0;
    const raw = subForm.discount_type === 'percent' ? (owed * value) / 100 : value;
    return Math.round(Math.min(Math.max(raw, 0), owed) * 100) / 100;
});

const subEditNetOwed = computed(() => Math.max(0, (parseFloat(subForm.amount_owed) || 0) - subEditDiscount.value));

// A discount label for the obligations table, e.g. "-20% (400)" or "-400".
function discountLabel(sub) {
    const amount = parseFloat(sub.discount_amount ?? 0);
    if (!sub.discount_type || amount <= 0) return null;
    return sub.discount_type === 'percent'
        ? `-${parseFloat(sub.discount_value)}% (${formatMoney(amount)})`
        : `-${formatMoney(amount)}`;
}

function submitSubEdit() {
    subForm.put(route('players.subscriptions.update', [props.player.id, editingSubId.value]), {
        preserveScroll: true,
        onSuccess: () => {
            showSubEditModal.value = false;
            subForm.reset();
            editingSubId.value = null;
        },
    });
}

const showSubRemoveModal = ref(false);
const removingSubId = ref(null);

function askRemoveSub(sub) {
    removingSubId.value = sub.id;
    showSubRemoveModal.value = true;
}

function confirmRemoveSub() {
    router.delete(route('players.subscriptions.destroy', [props.player.id, removingSubId.value]), {
        preserveScroll: true,
        onSuccess: () => {
            showSubRemoveModal.value = false;
            removingSubId.value = null;
        },
    });
}

function formatDate(val) {
    if (!val) return '-';
    return new Date(val).toLocaleDateString();
}

// A registration's dates are plain Y-m-d days: build them in local time so
// no timezone can move them to the day before.
function formatPlainDate(val) {
    const [year, month, day] = String(val).slice(0, 10).split('-').map(Number);
    return new Date(year, month - 1, day).toLocaleDateString();
}
</script>

<template>
    <Head :title="player.fullname || `${player.firstname} ${player.lastname}`" />

    <AuthenticatedLayout>
        <template #header>
            <div class="flex items-center gap-3">
                <Link :href="route('players.index')" class="text-slate-400 dark:text-slate-400 hover:text-slate-600 dark:hover:text-slate-300">
                    <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                </Link>
                <h1 class="text-xl font-bold text-slate-900 dark:text-slate-100">{{ player.fullname || `${player.firstname} ${player.lastname}` }}</h1>
                <Badge v-if="player.archived" :label="t('archived')" color="slate" />
            </div>
        </template>

        <div class="space-y-6">
            <!-- Info cards row -->
            <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
                <!-- Personal info -->
                <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800 lg:col-span-2">
                    <div class="flex items-start justify-between">
                        <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('basic_info') }}</h2>
                        <div class="flex flex-wrap items-center justify-end gap-2">
                            <BranchSwitch :branches="registrationTabs" :branch-id="shownBranchId" data-help="player-tabs" @switch="documentBranchId = $event" />
                            <IconButton :href="route('players.edit', player.id)" icon="pencil" :label="t('edit')" plain size="sm" />
                        </div>
                    </div>
                    <div class="mt-4 flex items-center gap-4" data-help="player-header">
                        <img v-if="player.picture_url" :src="player.picture_url" :alt="player.fullname || player.firstname" class="h-20 w-20 shrink-0 rounded-xl object-cover ring-1 ring-slate-200 dark:ring-slate-700" />
                        <div v-else class="flex h-20 w-20 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-2xl font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300">
                            {{ (player.firstname || player.fullname || '?').charAt(0).toUpperCase() }}
                        </div>
                        <div class="min-w-0">
                            <p class="break-words text-lg font-bold text-slate-900 dark:text-slate-100">{{ player.fullname || `${player.firstname} ${player.lastname}` }}</p>
                            <p class="font-mono text-sm text-slate-500 dark:text-slate-400">{{ shownMembershipId }}</p>
                        </div>
                    </div>
                    <dl class="mt-5 grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
                        <PlayerFieldRow icon="idcard" :label="t('membership_id')" :value="shownMembershipId" mono />
                        <PlayerFieldRow icon="calendar" :label="t('birthdate')">
                            {{ formatDate(player.birthdate) }}
                            <span v-if="player.age != null" class="ms-1 text-slate-500 dark:text-slate-400">({{ t('age_years', { age: player.age }) }})</span>
                        </PlayerFieldRow>
                        <PlayerFieldRow icon="user" :label="t('gender')" :value="genderLabel" />
                        <PlayerFieldRow v-if="!player.registrations?.length" icon="positions" :label="t('main_position')">
                            {{ player.position?.abbreviation || '—' }}
                            <span v-if="player.position?.name" class="text-slate-500 dark:text-slate-400">{{ player.position.name }}</span>
                            <span v-if="player.other_positions?.length" class="text-slate-500 dark:text-slate-400">
                                ·
                                <template v-for="(p, index) in player.other_positions" :key="p.id"><span :title="p.name">{{ p.abbreviation }}</span>{{ index < player.other_positions.length - 1 ? ', ' : '' }}</template>
                            </span>
                        </PlayerFieldRow>
                        <PlayerFieldRow v-if="!player.registrations?.length" icon="categories" :label="t('category')" :value="player.category?.localized_name || player.category?.name" />
                        <PlayerFieldRow v-if="!player.registrations?.length" icon="flag" :label="t('membership_status')" :value="player.status?.localized_name || player.status?.name" />
                        <PlayerFieldRow v-if="player.left_at && !player.registrations?.length" icon="calendar" :label="t('left_at')" :value="formatDate(player.left_at)" />
                        <PlayerFieldRow icon="location" :label="t('state')" :value="[player.city, player.wilaya?.localized_name || player.wilaya?.name || player.state].filter(Boolean).join(', ')" />
                        <PlayerFieldRow :label="t('phone')">
                            <template #icon><WhatsAppLink :phone="player.phones?.[0]" /></template>
                            <span v-if="player.phones?.[0]" dir="ltr" class="font-mono">{{ formatPhone(player.phones[0]) }}</span>
                            <template v-else>—</template>
                        </PlayerFieldRow>
                        <PlayerFieldRow icon="mail" :label="t('email')" :value="player.email" />
                        <PlayerFieldRow icon="jobs" :label="t('job')" :value="player.is_student ? t('student') : (player.member_job?.localized_name || player.member_job?.name)" />
                        <PlayerFieldRow icon="drop" :label="t('blood_group')" :value="player.health_blood_group_rhesus" />
                        <PlayerFieldRow v-if="!player.registrations?.length" icon="idcard" :label="t('licence_number')" :value="player.licence_number" />
                        <PlayerFieldRow v-if="!player.registrations?.length" icon="calendar" :label="t('join_year')" :value="player.join_year" />
                        <PlayerFieldRow v-if="!player.registrations?.length" icon="home" :label="t('branches')">
                            <span v-if="player.branches?.length" class="flex flex-wrap gap-1">
                                <span v-for="b in player.branches" :key="b.id" class="inline-flex items-center gap-1 rounded bg-slate-100 px-1.5 py-0.5 text-xs dark:bg-slate-800">
                                    <img v-if="b.logo_url" :src="b.logo_url" alt="" class="h-4 w-4 rounded-sm object-contain" />
                                    {{ b.localized_name || b.name }}
                                </span>
                            </span>
                            <span v-else>—</span>
                        </PlayerFieldRow>
                    </dl>
                    <RegistrationsSection data-help="player-registrations" :registrations="player.registrations" :groups="playerGroups" :other-positions="player.other_positions || []" :format-date="formatPlainDate" :player-id="player.id" :player-statuses="playerStatuses" />

                    <div v-if="player.emergency_contacts?.length || player.health_medical_conditions" class="mt-5 border-t border-slate-100 pt-4 dark:border-slate-800">
                        <template v-if="player.emergency_contacts?.length">
                            <p class="mb-2 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('emergency_contacts') }}</p>
                            <ul class="space-y-1">
                                <li v-for="contact in player.emergency_contacts" :key="contact.id" class="flex flex-wrap items-center gap-2 text-sm">
                                    <WhatsAppLink :phone="(contact.phones || [])[0]" />
                                    <span class="font-medium text-slate-800 dark:text-slate-200">{{ contact.name }}</span>
                                    <span v-if="contact.relationship" class="text-xs text-slate-500 dark:text-slate-400">{{ contact.relationship }}</span>
                                    <span dir="ltr" class="font-mono text-xs text-slate-600 dark:text-slate-300">{{ formatPhone((contact.phones || [])[0]) }}</span>
                                </li>
                            </ul>
                        </template>
                        <p v-if="player.health_medical_conditions" class="mt-3 text-sm">
                            <span class="text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('medical_notes') }}:</span>
                            {{ player.health_medical_conditions }}
                        </p>
                    </div>
                </div>

                <!-- Debt summary (Finance → view only) -->
                <div class="space-y-4">
                    <div v-if="canSeeMoney" data-help="player-debt" class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                        <p class="text-sm text-slate-500 dark:text-slate-400">{{ t('outstanding_debt') }}</p>
                        <p class="mt-2 text-3xl font-bold" :class="totalDebt > 0 ? 'text-rose-700 dark:text-rose-400' : 'text-emerald-700 dark:text-emerald-400'">
                            {{ formatMoney(totalDebt) }} <span class="text-base font-normal text-slate-400 dark:text-slate-400">{{ currencyLabel }}</span>
                        </p>
                        <div v-if="can('transactions', 'add')" class="mt-4">
                            <IconButton icon="money" :label="t('add_payment')" variant="primary" data-help="player-add-payment" @click="showPaymentModal = true" />
                        </div>
                    </div>

                    <ChangeOwedCard
                        v-if="canSeeMoney && changeOwed"
                        :player="player"
                        :change-owed="changeOwed"
                        :obligations="subscriptions"
                        :finance-accounts="financeAccounts"
                        :default-finance-account-id="defaultFinanceAccountId"
                    />

                    <div class="flex flex-wrap items-center gap-2 rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800" data-help="player-actions">
                        <IconButton :href="route('players.edit', player.id)" icon="pencil" :label="t('edit_player')" data-help="player-edit" />
                        <IconButton v-if="cardRegistrations.length > 1" icon="idcard" :label="t('member_card')" @click="showCardPicker = true" />
                        <IconButton v-else :href="cardHref(cardRegistrations[0]?.branch_id)" external target="_blank" icon="idcard" :label="t('member_card')" />
                        <IconButton icon="trash" :label="t('delete')" variant="danger" @click="showDeleteModal = true" />
                    </div>
                </div>
            </div>

            <!-- Family situation: father, mother, parents (owner 2026-12-18) -->
            <FamilySection :player="player" />

            <!-- Studies: only students carry an education section -->
            <AcademicSection v-if="player.is_student" :player="player" :branch-id="shownBranchId" :certificate-thresholds="certificateThresholds" :current-school-year="currentSchoolYear" :institutions="institutions" />

            <!-- Attendance: fetches its own data (attendance/view) after the profile has painted -->
            <AttendanceSection v-if="can('attendance', 'view')" :player="player" />
            <MatchesSection v-if="can('games', 'view')" :player="player" />
            <HandoutsSection v-if="handouts" :player="player" :handouts="handouts" />

            <!-- Documents: checklist + actions (absent without the documents permission) -->
            <div v-if="documents" class="space-y-3">
                <BranchSwitch :branches="documentBranches" :branch-id="shownBranchId" @switch="documentBranchId = $event" />
                <!-- Keyed, so an open form never carries over to another registration. -->
                <PlayerDocumentsCard
                    :key="shownDocuments.registration_id ?? 'alone'"
                    :player-id="player.id"
                    :checklist="shownDocuments"
                    :registration-id="shownDocuments.registration_id"
                />
            </div>

            <!-- Subscriptions (Finance → view only; changes need Subscriptions → edit) -->
            <div v-if="canSeeMoney" data-help="player-subscriptions-card" class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="flex items-center justify-between border-b border-slate-100 dark:border-slate-800 px-5 py-4">
                    <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('subscriptions') }}</h3>
                    <div class="flex items-center gap-2">
                        <!-- No href when nothing is ticked: a disabled button instead of a dead link. -->
                        <IconButton v-if="canPrintStatement && subscriptions.length" :href="statementHref" external target="_blank" icon="print" :label="t('receipts.print_statement')" size="sm" :disabled="!statementHref" data-help="player-subs-print" />
                        <IconButton v-if="can('subscriptions', 'edit')" icon="money" :label="t('assign_subscription')" variant="primary" size="sm" @click="showAssignSubModal = true" />
                        <IconButton v-if="can('subscriptions', 'edit')" icon="plus" :label="t('add_previous_debt')" size="sm" data-help="player-add-previous-debt" @click="showAddDebtModal = true" />
                    </div>
                </div>
                <div v-if="!subscriptions.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_data') }}</div>
                <!-- Phones: one card per subscription (PhoneCardList), same pattern as the players list -->
                <template v-else-if="isPhone">
                <label v-if="canPrintStatement" class="flex items-center gap-3 border-b border-slate-100 px-4 py-2 text-sm text-slate-600 dark:border-slate-800 dark:text-slate-300">
                    <input type="checkbox" :checked="allStatementTicked" @change="toggleStatementAll"
                        class="h-5 w-5 shrink-0 rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                    {{ t('select_all') }}
                </label>
                <PhoneCardList bare :items="subscriptions" :selected="canPrintStatement ? statementTicked : null" :select-label="() => t('receipts.statement_row')" @toggle="toggleStatement">
                    <template #title="{ item }">
                        {{ item.subscription?.name || item.label || '-' }}
                        <span v-if="item.is_legacy" class="ms-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium uppercase text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ t('previous_debt') }}</span>
                    </template>
                    <template #meta="{ item }">
                        <span>{{ item.subscription ? (item.subscription.year_label || t('subscription_kind_exceptional')) : (item.year || '-') }}</span>
                        <Badge :label="t(paymentStatus(item))" :color="paymentStatusColor(paymentStatus(item))" />
                    </template>
                    <template #below="{ item }">
                        <div class="flex flex-wrap gap-x-3 gap-y-0.5 text-xs">
                            <span>{{ t('amount') }}: <span class="tabular-nums">{{ formatMoney(item.amount_owed) }}</span></span>
                            <span v-if="discountLabel(item)" class="text-amber-700 dark:text-amber-400">{{ t('discount') }}: {{ discountLabel(item) }}</span>
                            <span class="text-emerald-700 dark:text-emerald-300">{{ t('amount_paid') }}: <span class="tabular-nums">{{ formatMoney(item.amount_paid) }}</span></span>
                        </div>
                    </template>
                    <template #aside="{ item }">
                        <span :class="parseFloat(item.remaining_amount) > 0 ? 'text-rose-700 dark:text-rose-300' : 'font-normal text-slate-500 dark:text-slate-400'">{{ formatMoney(item.remaining_amount) }}</span>
                    </template>
                    <template v-if="can('subscriptions', 'edit')" #actions="{ item }">
                        <IconButton icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openSubEdit(item)" />
                        <IconButton icon="trash" :label="t('remove')" variant="danger" plain size="sm" icon-only @click="askRemoveSub(item)" />
                    </template>
                </PhoneCardList>
                </template>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th v-if="canPrintStatement" class="w-10 px-4 py-3">
                                    <input type="checkbox" :checked="allStatementTicked" :aria-label="t('select_all')" @change="toggleStatementAll"
                                        class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                </th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('subscription') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('year') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('amount') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('discount') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('amount_paid') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('remaining') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('status') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="(sub, subIndex) in subscriptions" :key="sub.id">
                                <td v-if="canPrintStatement" class="w-10 px-4 py-3">
                                    <input type="checkbox" :checked="statementTicked.includes(sub.id)" :aria-label="t('receipts.statement_row')" @change="toggleStatement(sub.id)"
                                        class="rounded border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                </td>
                                <td class="px-4 py-3 text-sm text-slate-700 dark:text-slate-200">
                                    {{ sub.subscription?.name || sub.label || '-' }}
                                    <span v-if="sub.is_legacy" class="ms-1 rounded bg-slate-100 px-1.5 py-0.5 text-[10px] font-medium uppercase text-slate-500 dark:bg-slate-800 dark:text-slate-400">{{ t('previous_debt') }}</span>
                                </td>
                                <td class="px-4 py-3 text-sm text-slate-600 dark:text-slate-300">{{ sub.subscription ? (sub.subscription.year_label || t('subscription_kind_exceptional')) : (sub.year || '-') }}</td>
                                <td class="px-4 py-3 text-end text-sm">{{ formatMoney(sub.amount_owed) }}</td>
                                <td class="px-4 py-3 text-end text-sm">
                                    <span v-if="discountLabel(sub)" class="text-amber-700 dark:text-amber-400">{{ discountLabel(sub) }}</span>
                                    <span v-else class="text-slate-400 dark:text-slate-400">—</span>
                                </td>
                                <td class="px-4 py-3 text-end text-sm text-emerald-700 dark:text-emerald-300">{{ formatMoney(sub.amount_paid) }}</td>
                                <td class="px-4 py-3 text-end text-sm" :class="parseFloat(sub.remaining_amount) > 0 ? 'text-rose-700 font-semibold dark:text-rose-300' : 'text-slate-500 dark:text-slate-400'">
                                    {{ formatMoney(sub.remaining_amount) }}
                                </td>
                                <td class="px-4 py-3">
                                    <Badge :label="t(paymentStatus(sub))" :color="paymentStatusColor(paymentStatus(sub))" />
                                </td>
                                <td class="px-4 py-3 text-end whitespace-nowrap">
                                    <div v-if="can('subscriptions', 'edit')" class="inline-flex items-center gap-1">
                                        <IconButton icon="pencil" :label="t('edit')" plain size="sm" :data-help="subIndex === 0 ? 'player-sub-edit' : undefined" @click="openSubEdit(sub)" />
                                        <IconButton icon="trash" :label="t('remove')" variant="danger" plain size="sm" @click="askRemoveSub(sub)" />
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Transaction history (Finance → view only; changes need Transactions rights) -->
            <div v-if="canSeeMoney" data-help="player-history" class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="border-b border-slate-100 dark:border-slate-800 px-5 py-4">
                    <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('transaction_history') }}</h3>
                </div>
                <div v-if="!transactions.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_transactions') }}</div>
                <!-- Phones: one card per payment (PhoneCardList), same pattern as the players list -->
                <PhoneCardList v-else-if="isPhone" bare :items="transactions">
                    <template #title="{ item }">{{ item.display_title }}</template>
                    <template #meta="{ item }">
                        <span>{{ formatDate(item.transaction_date) }}</span>
                        <span>{{ statusLabel('payment_method', item.payment_method) }}</span>
                        <span>{{ accountLabel(item.finance_account) }}</span>
                    </template>
                    <template #aside="{ item }">
                        <span :class="item.transaction_type === 'income' ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300'">{{ item.transaction_type === 'income' ? '+' : '-' }}{{ formatMoney(item.amount) }}</span>
                    </template>
                    <template #actions="{ item }">
                        <IconButton v-if="item.transaction_type === 'income' && can('transactions', 'view')" :href="route('transactions.ticket', item.id)" external target="_blank" icon="print" :label="t('receipts.print_ticket')" plain size="sm" icon-only />
                        <IconButton v-if="can('transactions', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" icon-only @click="openEdit(item)" />
                        <IconButton v-if="can('transactions', 'delete')" icon="xcircle" :label="t('tx.cancel')" variant="danger" plain size="sm" icon-only @click="askRemove(item)" />
                    </template>
                </PhoneCardList>
                <div v-else class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200 dark:divide-slate-800">
                        <thead class="bg-slate-50 dark:bg-slate-950">
                            <tr>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('date') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('title') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('payment_method') }}</th>
                                <th class="px-4 py-3 text-start text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('cash_register') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ t('amount') }}</th>
                                <th class="px-4 py-3 text-end text-xs font-semibold uppercase text-slate-500 dark:text-slate-400"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                            <tr v-for="(tx, txIndex) in transactions" :key="tx.id">
                                <td class="px-4 py-3 text-sm text-slate-600 dark:text-slate-300">{{ formatDate(tx.transaction_date) }}</td>
                                <td class="px-4 py-3 text-sm text-slate-700 dark:text-slate-200">{{ tx.display_title }}</td>
                                <td class="px-4 py-3 text-sm text-slate-600 dark:text-slate-300">{{ statusLabel('payment_method', tx.payment_method) }}</td>
                                <td class="px-4 py-3 text-sm text-slate-600 dark:text-slate-300">{{ accountLabel(tx.finance_account) }}</td>
                                <td class="px-4 py-3 text-end text-sm font-semibold"
                                    :class="tx.transaction_type === 'income' ? 'text-emerald-700 dark:text-emerald-300' : 'text-rose-700 dark:text-rose-300'">
                                    {{ tx.transaction_type === 'income' ? '+' : '-' }}{{ formatMoney(tx.amount) }}
                                </td>
                                <td class="px-4 py-3 text-end whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1">
                                        <IconButton v-if="tx.transaction_type === 'income' && can('transactions', 'view')" :href="route('transactions.ticket', tx.id)" external target="_blank" icon="print" :label="t('receipts.print_ticket')" plain size="sm" icon-only :data-help="txIndex === 0 ? 'player-history-ticket' : undefined" />
                                        <IconButton v-if="can('transactions', 'edit')" icon="pencil" :label="t('edit')" plain size="sm" :data-help="txIndex === 0 ? 'player-history-edit' : undefined" @click="openEdit(tx)" />
                                        <IconButton v-if="can('transactions', 'delete')" icon="xcircle" :label="t('tx.cancel')" variant="danger" plain size="sm" @click="askRemove(tx)" />
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Equipment: work assignments and rentals, current then returned -->
            <div class="overflow-hidden rounded-2xl bg-white dark:bg-slate-900 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
                <div class="border-b border-slate-100 dark:border-slate-800 px-5 py-4">
                    <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('equipment') }}</h3>
                </div>
                <div v-if="!equipmentRentals.length" class="px-5 py-8 text-center text-sm text-slate-500 dark:text-slate-400">{{ t('no_data') }}</div>
                <div v-else class="divide-y divide-slate-100 dark:divide-slate-800">
                    <section v-for="group in equipmentGroups" :key="group.key" class="px-5 py-4">
                        <p class="mb-2 text-xs font-semibold uppercase text-slate-500 dark:text-slate-400">{{ group.label }} ({{ group.rows.length }})</p>
                        <ul class="space-y-2">
                            <li v-for="r in group.rows" :key="r.id" class="flex flex-wrap items-center gap-2 text-sm">
                                <RentalTypeBadge :type="r.type" />
                                <Link v-if="r.equipment_item?.catalog" :href="route('equipment.catalogs.show', r.equipment_item.catalog.id)" class="font-medium text-slate-800 hover:text-primary-600 dark:text-slate-200 dark:hover:text-primary-300">{{ r.equipment_item.catalog.name }}</Link>
                                <span v-if="r.equipment_item?.unique_identifier" class="font-mono text-xs text-slate-400">{{ r.equipment_item.unique_identifier }}</span>
                                <span v-if="(r.quantity ?? 1) > 1" class="text-xs text-slate-500 dark:text-slate-400">× {{ r.return_date ? r.quantity : r.quantity - (r.returned_quantity ?? 0) }}</span>
                                <span class="text-xs text-slate-500 dark:text-slate-400">{{ t('equipment.out_since') }} {{ formatDate(r.checkout_date) }}</span>
                                <span v-if="r.return_date" class="text-xs text-slate-500 dark:text-slate-400">· {{ t('equipment.returned_on') }} {{ formatDate(r.return_date) }}</span>
                                <Badge v-else-if="r.is_overdue" :label="t('overdue')" color="rose" />
                            </li>
                        </ul>
                    </section>
                </div>
            </div>
        </div>

        <!-- Payment modal -->
        <Modal :show="showCardPicker" @close="showCardPicker = false" max-width="md">
            <div class="p-6">
                <h3 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('member_card_pick_branch') }}</h3>
                <ul class="mt-4 space-y-2">
                    <li v-for="registration in cardRegistrations" :key="registration.id">
                        <a :href="cardHref(registration.branch_id)" target="_blank" rel="noopener"
                            class="flex items-center justify-between gap-3 rounded-lg border border-slate-200 px-3 py-2 text-sm font-medium text-slate-900 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-100 dark:hover:bg-slate-800"
                            @click="showCardPicker = false">
                            <span class="min-w-0 truncate">{{ registration.branch?.localized_name || registration.branch?.name }}</span>
                            <span class="shrink-0 font-mono text-xs text-slate-500 dark:text-slate-400" dir="ltr">{{ registration.membership_id || '—' }}</span>
                        </a>
                    </li>
                </ul>
            </div>
        </Modal>

        <!-- The money modals: only with Finance → view -->
        <template v-if="canSeeMoney">
        <Modal :show="showPaymentModal" @close="showPaymentModal = false" max-width="md">
            <form @submit.prevent="submitPayment" class="p-6">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('add_payment') }}</h3>
                <div class="mt-4 space-y-4">
                    <div data-help="payment-category">
                        <InputLabel :value="t('payment_category')" />
                        <select v-model="paymentForm.category" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                            <option value="subscription">{{ t('subscription') }}</option>
                            <option value="donation">{{ t('donation') }}</option>
                            <option value="debt_payment">{{ t('debt_payment') }}</option>
                        </select>
                    </div>
                    <div v-if="paymentForm.category === 'subscription'" data-help="payment-subscriptions">
                        <InputLabel :value="t('payment_subscriptions')" />
                        <p v-if="payableOptions.length > 1" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('payment_order_hint') }}</p>
                        <ul class="mt-2 max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-300 dark:divide-slate-800 dark:border-slate-700">
                            <li v-for="opt in payableOptions" :key="opt.key">
                                <label class="flex cursor-pointer items-start gap-2 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50 dark:text-slate-200 dark:hover:bg-slate-800">
                                    <input type="checkbox" :checked="payOrder(opt.key) > 0" class="mt-0.5 rounded border-slate-300 text-primary-600 shadow-sm focus:ring-primary-500" @change="togglePayable(opt.key)" />
                                    <span class="flex-1">
                                        {{ opt.text }}
                                        <span v-if="payOrder(opt.key) && showAmountField && selectedPayables.length > 1" class="block text-xs text-slate-500 dark:text-slate-400" dir="auto">
                                            {{ t('payment_pays', { amount: formatMoney(allocation.lines[opt.key] ?? 0) }) }}
                                        </span>
                                    </span>
                                    <span v-if="payOrder(opt.key)" class="shrink-0 rounded-full bg-primary-100 px-2 text-xs font-semibold text-primary-700 dark:bg-primary-900/40 dark:text-primary-300">#{{ payOrder(opt.key) }}</span>
                                </label>
                            </li>
                            <li v-if="!payableOptions.length" class="px-3 py-2 text-sm text-slate-500 dark:text-slate-400">{{ t('payment_nothing_due') }}</li>
                        </ul>
                        <div v-if="selectedPayables.length > 1" class="mt-2 flex justify-between text-sm font-semibold text-slate-900 dark:text-slate-100">
                            <span>{{ t('total') }}</span>
                            <span class="tabular-nums">{{ formatMoney(selectedTotal) }}</span>
                        </div>
                        <InputError :message="paymentForm.errors.subscription_id" class="mt-1" />
                    </div>
                    <div v-if="paymentForm.category === 'debt_payment'">
                        <InputLabel :value="t('payment_debt_lines')" />
                        <p v-if="debtLines.length" class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('payment_debt_order_hint') }}</p>
                        <ul class="mt-2 max-h-64 divide-y divide-slate-100 overflow-y-auto rounded-lg border border-slate-300 dark:divide-slate-800 dark:border-slate-700">
                            <li v-for="line in debtLines" :key="line.key" class="px-3 py-2 text-sm text-slate-700 dark:text-slate-200">
                                {{ line.text }} — {{ t('remaining') }}: {{ formatMoney(line.due) }}
                                <span v-if="allocation.lines[line.key] > 0" class="block text-xs text-slate-500 dark:text-slate-400" dir="auto">
                                    {{ t('payment_pays', { amount: formatMoney(allocation.lines[line.key]) }) }}
                                </span>
                            </li>
                            <li v-if="!debtLines.length" class="px-3 py-2 text-sm text-slate-500 dark:text-slate-400">{{ t('payment_nothing_due') }}</li>
                        </ul>
                        <div v-if="debtLines.length > 1" class="mt-2 flex justify-between text-sm font-semibold text-slate-900 dark:text-slate-100">
                            <span>{{ t('total') }}</span>
                            <span class="tabular-nums">{{ formatMoney(debtTotal) }}</span>
                        </div>
                    </div>
                    <label v-if="canExempt" data-help="payment-exempt" class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input type="checkbox" v-model="paymentForm.is_exempt" class="rounded border-slate-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                        {{ t('exempt') }} — {{ t('exempt_hint') }}
                    </label>
                    <div v-if="showAmountField" data-help="payment-amount">
                        <InputLabel :value="t('amount')" />
                        <TextInput v-model="paymentForm.amount" type="number" step="0.01" min="0" class="mt-1 w-full" :required="showAmountField" />
                        <fieldset v-if="paymentForm.category !== 'donation' && allocation.extra > 0" data-help="payment-surplus" class="mt-2 rounded-lg bg-amber-50 p-3 text-sm dark:bg-amber-900/20">
                            <legend class="sr-only">{{ t('change.surplus_title', { amount: formatMoney(allocation.extra) }) }}</legend>
                            <p aria-hidden="true" class="text-xs font-medium text-amber-800 dark:text-amber-300">{{ t('change.surplus_title', { amount: formatMoney(allocation.extra) }) }}</p>
                            <label class="mt-2 flex items-start gap-2 text-slate-700 dark:text-slate-200">
                                <input v-model="paymentForm.surplus_mode" type="radio" value="change" class="mt-0.5 border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                <span>{{ t('change.surplus_change') }}</span>
                            </label>
                            <label class="mt-1 flex items-start gap-2 text-slate-700 dark:text-slate-200">
                                <input v-model="paymentForm.surplus_mode" type="radio" value="donation" class="mt-0.5 border-slate-300 text-primary-600 focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" />
                                <span>{{ t('change.surplus_donation') }}</span>
                            </label>
                            <InputError :message="paymentForm.errors.surplus_mode" class="mt-1" />
                        </fieldset>
                        <InputError :message="paymentForm.errors.amount" class="mt-1" />
                    </div>
                    <div data-help="payment-method">
                        <InputLabel :value="t('payment_method')" />
                        <select v-model="paymentForm.payment_method" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                            <option value="cash">{{ t('cash') }}</option>
                            <option value="ccp">{{ t('ccp') }}</option>
                            <option value="baridimob">{{ t('baridimob') }}</option>
                        </select>
                    </div>
                    <div data-help="payment-register">
                        <InputLabel :value="t('destination_register')" />
                        <select v-model="paymentForm.finance_account_id" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" :required="showAmountField">
                            <option value="" disabled>{{ t('select_cash_register') }}</option>
                            <option v-for="account in financeAccounts" :key="account.id" :value="account.id">
                                {{ accountLabel(account) }}
                            </option>
                        </select>
                        <InputError :message="paymentForm.errors.finance_account_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('description')" />
                        <textarea v-model="paymentForm.description" rows="2" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" />
                    </div>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showPaymentModal = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="paymentForm.processing" data-help="payment-save">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <!-- Edit payment modal -->
        <Modal :show="showEditModal" @close="showEditModal = false" max-width="md">
            <form @submit.prevent="submitEdit" class="p-6">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('edit_payment') }}</h3>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('edit_payment_hint') }}</p>
                <div class="mt-4 space-y-4">
                    <div data-help="payment-edit-amount">
                        <InputLabel :value="t('amount')" />
                        <TextInput v-model="editForm.amount" type="number" step="0.01" min="0" class="mt-1 w-full" required />
                        <InputError :message="editForm.errors.amount" class="mt-1" />
                    </div>
                    <div v-if="editCarriesChange" data-help="payment-edit-change">
                        <InputLabel :value="t('change.edit_amount')" for="payment-edit-change" />
                        <TextInput id="payment-edit-change" v-model="editForm.change_amount" type="number" step="0.01" min="0" class="mt-1 w-full" required />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('change.edit_hint') }}</p>
                        <InputError :message="editForm.errors.change_amount" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('payment_method')" />
                        <select v-model="editForm.payment_method" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                            <option v-for="method in paymentMethodOptions(editForm.payment_method)" :key="method" :value="method">{{ statusLabel('payment_method', method) }}</option>
                        </select>
                    </div>
                    <div>
                        <InputLabel :value="t('destination_register')" />
                        <select v-model="editForm.finance_account_id" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" required>
                            <option value="" disabled>{{ t('select_cash_register') }}</option>
                            <option v-for="account in financeAccounts" :key="account.id" :value="account.id">
                                {{ accountLabel(account) }}
                            </option>
                        </select>
                        <InputError :message="editForm.errors.finance_account_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('description')" />
                        <textarea v-model="editForm.description" rows="2" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 shadow-sm focus:border-primary-500 focus:ring-primary-500" />
                    </div>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showEditModal = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="editForm.processing" data-help="payment-edit-save">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <CancelTransactionModal :show="!!cancellingPayment" :transaction="cancellingPayment" :finance-accounts="financeAccounts" @close="cancellingPayment = null" />

        <!-- Edit subscription obligation modal -->
        <Modal :show="showSubEditModal" @close="showSubEditModal = false" max-width="md">
            <form @submit.prevent="submitSubEdit" class="p-6">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ editingSubIsManual ? t('edit_previous_debt') : t('edit_subscription') }}</h3>
                <div class="mt-4 space-y-4">
                    <div v-if="editingSubIsManual">
                        <InputLabel :value="t('label')" />
                        <TextInput v-model="subForm.label" type="text" class="mt-1 w-full" />
                        <InputError :message="subForm.errors.label" class="mt-1" />
                    </div>
                    <div v-if="editingSubIsManual">
                        <InputLabel :value="t('year')" />
                        <TextInput v-model="subForm.year" type="number" min="1900" max="2999" class="mt-1 w-full" />
                        <InputError :message="subForm.errors.year" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('amount_owed')" />
                        <TextInput v-model="subForm.amount_owed" type="number" step="0.01" min="0" class="mt-1 w-full" required />
                        <InputError :message="subForm.errors.amount_owed" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('due_date')" />
                        <TextInput v-model="subForm.due_date" type="date" class="mt-1 w-full" />
                        <InputError :message="subForm.errors.due_date" class="mt-1" />
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2" data-help="sub-discount">
                        <div>
                            <InputLabel :value="t('discount')" />
                            <select v-model="subForm.discount_type" class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 dark:bg-slate-900 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                                <option value="">{{ t('no_discount') }}</option>
                                <option value="percent">{{ t('discount_percent') }}</option>
                                <option value="amount">{{ t('discount_amount') }}</option>
                            </select>
                            <InputError :message="subForm.errors.discount_type" class="mt-1" />
                        </div>
                        <div v-if="subForm.discount_type">
                            <InputLabel :value="subForm.discount_type === 'percent' ? '%' : t('amount')" />
                            <TextInput v-model="subForm.discount_value" type="number" step="0.01" min="0"
                                :max="subForm.discount_type === 'percent' ? 100 : undefined" class="mt-1 w-full" />
                            <InputError :message="subForm.errors.discount_value" class="mt-1" />
                        </div>
                    </div>
                    <p v-if="subEditDiscount > 0" data-help="sub-net-owed" class="rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                        {{ t('discount') }}: −{{ formatMoney(subEditDiscount) }} · <span class="font-semibold">{{ t('net_owed') }}: {{ formatMoney(subEditNetOwed) }}</span>
                    </p>
                    <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input type="checkbox" v-model="subForm.is_exempt" class="rounded border-slate-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                        {{ t('exempt') }}
                    </label>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showSubEditModal = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="subForm.processing" data-help="sub-edit-save">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <ConfirmModal
            :show="showSubRemoveModal"
            :title="t('remove')"
            :message="t('remove_subscription_warning')"
            @confirm="confirmRemoveSub"
            @cancel="showSubRemoveModal = false"
        />

        <!-- Assign a catalog subscription (unpaid) modal -->
        <Modal :show="showAssignSubModal" @close="showAssignSubModal = false" max-width="md">
            <form @submit.prevent="submitAssignSub" class="p-6">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('assign_subscription') }}</h3>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('assign_subscription_hint') }}</p>
                <div v-if="!assignableSubscriptions.length" class="mt-4 rounded-lg bg-slate-50 dark:bg-slate-950 px-4 py-3 text-sm text-slate-600 dark:text-slate-300">
                    {{ t('no_subscription_to_assign') }}
                </div>
                <div v-else class="mt-4">
                    <InputLabel :value="t('subscription')" />
                    <select v-model="assignSubForm.subscription_id" required class="mt-1 w-full rounded-lg border-slate-300 dark:border-slate-700 dark:bg-slate-900 shadow-sm focus:border-primary-500 focus:ring-primary-500">
                        <option value="" disabled>{{ t('subscription') }}</option>
                        <option v-for="s in assignableSubscriptions" :key="s.subscription_id" :value="s.subscription_id">
                            {{ s.name }} ({{ s.year_label || t('subscription_kind_exceptional') }}){{ s.is_mandatory ? '' : ' — ' + t('optional') }} — {{ t('amount_owed') }}: {{ formatMoney(s.amount_owed) }}
                        </option>
                    </select>
                    <InputError :message="assignSubForm.errors.subscription_id || assignSubForm.errors.player_id" class="mt-1" />
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showAssignSubModal = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="!assignSubForm.subscription_id || assignSubForm.processing">{{ t('assign') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <!-- Add previous / manual debt modal -->
        <Modal :show="showAddDebtModal" @close="showAddDebtModal = false" max-width="md">
            <form @submit.prevent="submitAddDebt" class="p-6">
                <h3 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('add_previous_debt') }}</h3>
                <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('previous_debt_hint') }}</p>
                <div class="mt-4 space-y-4">
                    <div data-help="debt-label">
                        <InputLabel :value="t('label')" />
                        <TextInput v-model="debtForm.label" type="text" class="mt-1 w-full" required />
                        <InputError :message="debtForm.errors.label" class="mt-1" />
                    </div>
                    <div data-help="debt-amount">
                        <InputLabel :value="t('amount_owed')" />
                        <TextInput v-model="debtForm.amount_owed" type="number" step="0.01" min="0.01" class="mt-1 w-full" required />
                        <InputError :message="debtForm.errors.amount_owed" class="mt-1" />
                    </div>
                    <div data-help="debt-year">
                        <InputLabel :value="t('year')" />
                        <TextInput v-model="debtForm.year" type="number" min="1900" max="2999" class="mt-1 w-full" required />
                        <InputError :message="debtForm.errors.year" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('due_date')" />
                        <TextInput v-model="debtForm.due_date" type="date" class="mt-1 w-full" />
                        <InputError :message="debtForm.errors.due_date" class="mt-1" />
                    </div>
                    <label class="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-200">
                        <input type="checkbox" v-model="debtForm.is_exempt" class="rounded border-slate-300 text-primary-600 shadow-sm focus:ring-primary-500" />
                        {{ t('exempt') }}
                    </label>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showAddDebtModal = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="debtForm.processing" data-help="debt-save">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>
        </template>

        <ConfirmModal
            :show="showDeleteModal"
            :title="t('delete')"
            :message="t('delete_player_warning')"
            @confirm="deletePlayer"
            @cancel="showDeleteModal = false"
        />
    </AuthenticatedLayout>
</template>
