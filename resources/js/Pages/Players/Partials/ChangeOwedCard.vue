<script setup>
import Modal from '@/Components/Modal.vue';
import InputLabel from '@/Components/InputLabel.vue';
import TextInput from '@/Components/TextInput.vue';
import InputError from '@/Components/InputError.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import SecondaryButton from '@/Components/SecondaryButton.vue';
import IconButton from '@/Components/IconButton.vue';
import { useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan';
import { useCurrency } from '@/Composables/useCurrency';
import { useFormatMoney } from '@/Composables/useFormatMoney';
import { useFinanceAccountLabel } from '@/Composables/useFinanceAccountLabel';
import { applyCap, openObligations, round2 } from '@/lib/changeOwed';

// What the club owes this player (paid beyond what was due, kept as change)
// and the two ways to settle it (spec 2026-12-18, P5). Hidden with no line.
const props = defineProps({
    player: { type: Object, required: true },
    changeOwed: { type: Object, required: true },
    obligations: { type: Array, default: () => [] },
    financeAccounts: { type: Array, default: () => [] },
    defaultFinanceAccountId: { type: [Number, String], default: '' },
});

const { t } = useI18n();
const { can } = useCan();
const { currencyLabel } = useCurrency();
const { formatMoney } = useFormatMoney();
const { accountLabel } = useFinanceAccountLabel();

const total = computed(() => round2(props.changeOwed?.total));
const lines = computed(() => props.changeOwed?.lines ?? []);
const canSettle = computed(() => total.value > 0 && can('finance', 'add'));
const open = computed(() => openObligations(props.obligations));

const obligationLabel = (o) => `${o.name || t('previous_debt')} (${o.year || t('subscription_kind_exceptional')})`;
const settlementLabel = (s) => (s.kind === 'applied' ? t('change.settled_applied') : t('change.settled_cash_back'));
const selectClass = 'mt-1 w-full rounded-lg border-slate-300 shadow-sm focus:border-primary-500 focus:ring-primary-500 dark:border-slate-700 dark:bg-slate-800 dark:text-slate-100';

// --- Give back ---
const showGiveBack = ref(false);
const giveBackForm = useForm({ amount: '', finance_account_id: '', description: '' });

function openGiveBack() {
    giveBackForm.clearErrors();
    giveBackForm.amount = String(total.value);
    giveBackForm.finance_account_id = props.defaultFinanceAccountId || '';
    giveBackForm.description = '';
    showGiveBack.value = true;
}

function submitGiveBack() {
    giveBackForm.post(route('players.change.give-back', props.player.id), {
        preserveScroll: true,
        onSuccess: () => { showGiveBack.value = false; },
    });
}

// --- Use for payment: tick order = pay order, as in the payment form ---
const showUse = ref(false);
const pickedIds = ref([]);
const picked = computed(() => pickedIds.value.map((id) => open.value.find((o) => o.id === id)).filter(Boolean));
const cap = computed(() => applyCap(total.value, picked.value));
const applyForm = useForm({ amount: '', finance_account_id: '', description: '' });

function openUse() {
    applyForm.clearErrors();
    pickedIds.value = [];
    applyForm.amount = '';
    applyForm.finance_account_id = props.defaultFinanceAccountId || '';
    applyForm.description = '';
    showUse.value = true;
}

function togglePick(id) {
    const index = pickedIds.value.indexOf(id);
    if (index === -1) pickedIds.value.push(id);
    else pickedIds.value.splice(index, 1);
}

// Each tick proposes the most the change can pay; the user may lower it.
watch(pickedIds, () => {
    applyForm.amount = cap.value > 0 ? String(cap.value) : '';
}, { deep: true });

function submitUse() {
    applyForm
        .transform((data) => ({ ...data, player_subscription_ids: [...pickedIds.value] }))
        .post(route('players.change.apply', props.player.id), {
            preserveScroll: true,
            onSuccess: () => { showUse.value = false; },
        });
}
</script>

<template>
    <div v-if="lines.length" data-help="player-change-owed" class="rounded-2xl bg-white p-6 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
        <p class="text-sm text-slate-500 dark:text-slate-400">{{ t('change.card_title') }}</p>
        <p class="mt-2 text-3xl font-bold" :class="total > 0 ? 'text-amber-700 dark:text-amber-400' : 'text-slate-500 dark:text-slate-400'">
            {{ formatMoney(total) }} <span class="text-base font-normal text-slate-400 dark:text-slate-400">{{ currencyLabel }}</span>
        </p>
        <div v-if="canSettle" class="mt-4 flex flex-wrap gap-2">
            <IconButton icon="restore" :label="t('change.give_back')" data-help="player-change-give-back" @click="openGiveBack" />
            <IconButton v-if="open.length" icon="money" :label="t('change.use_for_payment')" variant="primary" data-help="player-change-use" @click="openUse" />
        </div>
        <ul class="mt-4 divide-y divide-slate-100 text-sm dark:divide-slate-800">
            <li v-for="line in lines" :key="line.id" class="py-2">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                    <span class="text-slate-700 dark:text-slate-200"><bdi dir="ltr">{{ line.date }}</bdi> · {{ formatMoney(line.amount) }}</span>
                    <span class="text-xs font-semibold" :class="line.status === 'open' ? 'text-amber-700 dark:text-amber-400' : 'text-emerald-700 dark:text-emerald-400'">
                        {{ line.status === 'open' ? t('change.remaining', { amount: formatMoney(line.remaining) }) : t('change.status_settled') }}
                    </span>
                </div>
                <p v-for="s in line.settlements" :key="s.id" class="mt-0.5 break-words text-xs text-slate-500 dark:text-slate-400">
                    {{ settlementLabel(s) }} · {{ formatMoney(s.amount) }} · <bdi dir="ltr">{{ s.date }}</bdi><span v-if="s.by"> · {{ s.by }}</span>
                </p>
            </li>
        </ul>

        <Modal :show="showGiveBack" max-width="md" @close="showGiveBack = false">
            <form class="p-6" @submit.prevent="submitGiveBack">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('change.give_back_title') }}</h2>
                <div class="mt-4 space-y-4">
                    <div>
                        <InputLabel :value="t('amount')" />
                        <TextInput v-model="giveBackForm.amount" type="number" step="0.01" min="0.01" :max="total" class="mt-1 w-full" required />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('change.at_most', { amount: formatMoney(total) }) }}</p>
                        <InputError :message="giveBackForm.errors.amount" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('change.register_out')" />
                        <select v-model="giveBackForm.finance_account_id" :class="selectClass">
                            <option value="" disabled>{{ t('select_cash_register') }}</option>
                            <option v-for="account in financeAccounts" :key="account.id" :value="account.id">{{ accountLabel(account) }}</option>
                        </select>
                        <InputError :message="giveBackForm.errors.finance_account_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('description')" />
                        <textarea v-model="giveBackForm.description" rows="2" :class="selectClass" />
                    </div>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showGiveBack = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="giveBackForm.processing">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>

        <Modal :show="showUse" max-width="md" @close="showUse = false">
            <form class="p-6" @submit.prevent="submitUse">
                <h2 class="text-lg font-semibold text-slate-900 dark:text-slate-100">{{ t('change.use_title') }}</h2>
                <p class="mt-1 text-sm text-slate-600 dark:text-slate-300">{{ t('change.use_hint') }}</p>
                <div class="mt-4 space-y-4">
                    <div>
                        <InputLabel :value="t('change.pick_debts')" />
                        <ul class="mt-1 space-y-1">
                            <li v-for="o in open" :key="o.id">
                                <label class="flex items-center justify-between gap-2 rounded-lg px-2 py-1.5 text-sm hover:bg-slate-50 dark:hover:bg-slate-800">
                                    <span class="flex min-w-0 items-center gap-2">
                                        <input type="checkbox" :checked="pickedIds.includes(o.id)" class="rounded border-slate-300 text-primary-600 shadow-sm focus:ring-primary-500 dark:border-slate-600 dark:bg-slate-800" @change="togglePick(o.id)" />
                                        <span v-if="pickedIds.includes(o.id)" class="text-xs font-semibold text-primary-600 dark:text-primary-300">#{{ pickedIds.indexOf(o.id) + 1 }}</span>
                                        <span class="truncate text-slate-700 dark:text-slate-200">{{ obligationLabel(o) }}</span>
                                    </span>
                                    <span class="shrink-0 tabular-nums text-slate-500 dark:text-slate-400">{{ formatMoney(o.due) }}</span>
                                </label>
                            </li>
                        </ul>
                        <InputError :message="applyForm.errors.player_subscription_ids" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('amount')" />
                        <TextInput v-model="applyForm.amount" type="number" step="0.01" min="0.01" :max="cap || undefined" class="mt-1 w-full" required />
                        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">{{ t('change.at_most', { amount: formatMoney(cap) }) }}</p>
                        <InputError :message="applyForm.errors.amount" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('change.register')" />
                        <select v-model="applyForm.finance_account_id" :class="selectClass">
                            <option value="" disabled>{{ t('select_cash_register') }}</option>
                            <option v-for="account in financeAccounts" :key="account.id" :value="account.id">{{ accountLabel(account) }}</option>
                        </select>
                        <InputError :message="applyForm.errors.finance_account_id" class="mt-1" />
                    </div>
                    <div>
                        <InputLabel :value="t('description')" />
                        <textarea v-model="applyForm.description" rows="2" :class="selectClass" />
                    </div>
                </div>
                <div class="mt-6 flex justify-end gap-3">
                    <SecondaryButton type="button" @click="showUse = false">{{ t('cancel') }}</SecondaryButton>
                    <PrimaryButton :disabled="applyForm.processing || !picked.length">{{ t('save') }}</PrimaryButton>
                </div>
            </form>
        </Modal>
    </div>
</template>
