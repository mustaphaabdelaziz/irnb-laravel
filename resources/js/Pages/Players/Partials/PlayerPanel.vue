<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import BranchSwitch from '@/Components/Attendance/BranchSwitch.vue';
import IconButton from '@/Components/IconButton.vue';
import MenuButton from '@/Components/MenuButton.vue';
import WhatsAppLink from '@/Components/WhatsAppLink.vue';
import { formatPhone } from '@/lib/phone';
import { useCan } from '@/Composables/useCan';
import { useCurrency } from '@/Composables/useCurrency';
import { useFormatDate } from '@/Composables/useFormatDate';
import { useFormatMoney } from '@/Composables/useFormatMoney';

// The player panel (spec 2026-12-20 §1). Computer (xl): a column that stays put
// while the workspace scrolls. Below xl: a compact header (identity, a phone line
// and chips on one side, debt and actions on the other); the other facts and the
// medical box live in the Profile tab there, and the medical alert becomes a chip.
const props = defineProps({
    player: { type: Object, required: true },
    membershipId: { type: String, default: '' },
    branches: { type: Array, default: () => [] },
    branchId: { type: Number, default: null },
    canSeeMoney: { type: Boolean, default: false },
    totalDebt: { type: Number, default: 0 },
    menuItems: { type: Array, default: () => [] },
    missingDocuments: { type: Number, default: 0 },
});
const emit = defineEmits(['switch-branch', 'pay']);

const { t } = useI18n();
const { can } = useCan();
const { currencyLabel } = useCurrency();
const { formatDate } = useFormatDate();
const { formatMoney } = useFormatMoney();

const name = computed(() => props.player.fullname || `${props.player.firstname} ${props.player.lastname}`);
const registration = computed(() => (props.player.registrations ?? []).find((r) => r.branch_id === props.branchId) ?? null);
const statusName = computed(() => registration.value?.status?.localized_name || registration.value?.status?.name
    || props.player.status?.localized_name || props.player.status?.name || null);
const statusLeft = computed(() => (registration.value?.status ?? props.player.status)?.code === 'left');
const placeName = computed(() => [
    registration.value?.branch?.localized_name || registration.value?.branch?.name,
    registration.value?.category?.localized_name || registration.value?.category?.name || props.player.category?.localized_name || props.player.category?.name,
].filter(Boolean).join(' · '));
const contact = computed(() => props.player.emergency_contacts?.[0] ?? null);
// The compact header's phone: the player's own, else the first contact's, named by relationship.
const reach = computed(() => {
    if (props.player.phones?.[0]) return { phone: props.player.phones[0], label: null };
    const phone = contact.value?.phones?.[0];
    return phone ? { phone, label: contact.value.relationship || contact.value.name || null } : null;
});
const medical = computed(() => props.player.health_medical_conditions || null);
const blood = computed(() => props.player.health_blood_group_rhesus || null);
const CHIP = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium';
</script>

<template>
    <aside data-help="player-panel" class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800 sm:p-5 md:grid md:grid-cols-[minmax(0,1fr)_auto] md:items-center md:gap-x-6 xl:sticky xl:top-20 xl:block">
        <div class="min-w-0">
            <div class="flex items-center gap-3" data-help="player-header">
                <img v-if="player.picture_url" :src="player.picture_url" :alt="name" class="h-12 w-12 shrink-0 rounded-xl object-cover ring-1 ring-slate-200 dark:ring-slate-700 xl:h-16 xl:w-16" />
                <div v-else class="flex h-12 w-12 shrink-0 items-center justify-center rounded-xl bg-primary-50 text-xl font-bold text-primary-600 ring-1 ring-primary-100 dark:bg-primary-500/10 dark:text-primary-300 dark:ring-primary-500/20 xl:h-16 xl:w-16 xl:text-2xl">
                    {{ name.charAt(0).toUpperCase() }}
                </div>
                <div class="min-w-0">
                    <p class="break-words text-base font-bold text-slate-900 dark:text-slate-100 xl:text-lg">{{ name }}</p>
                    <p class="text-sm text-slate-500 dark:text-slate-400">
                        <span class="font-mono">{{ membershipId || '—' }}</span>
                        <template v-if="player.age != null"> · {{ t('age_years', { age: player.age }) }}</template>
                    </p>
                    <!-- Below xl the facts list is hidden: the phone to reach (the player's, else the first contact's) stays one tap away (owner 2026-12-20). -->
                    <p v-if="reach" class="mt-0.5 flex min-w-0 items-center gap-1.5 text-sm text-slate-500 dark:text-slate-400 xl:hidden" data-help="player-reach">
                        <span v-if="reach.label" class="truncate">{{ reach.label }}:</span>
                        <a :href="`tel:${reach.phone}`" dir="ltr" class="shrink-0 font-mono font-medium text-slate-700 hover:underline dark:text-slate-200">{{ formatPhone(reach.phone) }}</a>
                        <WhatsAppLink :phone="reach.phone" />
                    </p>
                </div>
            </div>
            <div class="mt-3 flex flex-wrap items-center gap-1.5">
                <span v-if="statusName" :class="[CHIP, statusLeft ? 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300' : 'bg-emerald-50 text-emerald-700 dark:bg-emerald-500/10 dark:text-emerald-300']">{{ statusName }}</span>
                <span v-if="placeName" :class="[CHIP, 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300']">{{ placeName }}</span>
                <!-- The chip names the condition itself, cut to one line; the full text is in its title (spec 2026-12-20). -->
                <span v-if="medical" :class="[CHIP, 'max-w-[12rem] bg-amber-50 text-amber-800 dark:bg-amber-500/10 dark:text-amber-300 xl:hidden']" :title="medical"><span class="min-w-0 truncate">⚠ {{ medical }}</span></span>
                <span v-if="missingDocuments" :class="[CHIP, 'bg-amber-50 text-amber-800 dark:bg-amber-500/10 dark:text-amber-300 xl:hidden']">{{ t('player_page.missing_documents_chip', { count: missingDocuments }) }}</span>
            </div>
            <BranchSwitch class="mt-3" :branches="branches" :branch-id="branchId" data-help="player-tabs" @switch="emit('switch-branch', $event)" />
        </div>

        <div class="mt-4 flex items-stretch gap-2 md:mt-0 xl:mt-4 xl:block xl:space-y-3" data-help="player-actions">
            <div v-if="canSeeMoney" data-help="player-debt" class="flex min-w-0 flex-1 flex-col justify-center rounded-xl px-3 py-2 xl:py-3"
                 :class="totalDebt > 0 ? 'bg-rose-50 dark:bg-rose-500/10' : 'bg-emerald-50 dark:bg-emerald-500/10'">
                <span class="text-xs text-slate-500 dark:text-slate-400">{{ t('outstanding_debt') }}</span>
                <span class="text-base font-bold tabular-nums xl:text-xl" :class="totalDebt > 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300'">
                    {{ formatMoney(totalDebt) }} <span class="text-xs font-normal text-slate-500 dark:text-slate-400">{{ currencyLabel }}</span>
                </span>
            </div>
            <div class="flex shrink-0 items-center gap-2">
                <IconButton v-if="canSeeMoney && can('transactions', 'add')" icon="money" :label="t('add_payment')" variant="primary" data-help="player-add-payment" @click="emit('pay')" />
                <IconButton :href="route('players.edit', player.id)" icon="pencil" :label="t('edit_player')" data-help="player-edit" />
                <MenuButton icon="more" :label="t('more_actions')" :items="menuItems" data-help="player-more" />
            </div>
        </div>

        <div v-if="medical || blood" class="mt-4 hidden rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300 xl:block">
            <p v-if="medical" class="font-semibold">⚠ {{ medical }}</p>
            <p v-if="blood">{{ t('blood_group') }}: <span dir="ltr">{{ blood }}</span></p>
        </div>
        <dl class="mt-4 hidden space-y-2 text-sm xl:block">
            <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">{{ t('birthdate') }}</dt>
                <dd class="text-end font-medium text-slate-800 dark:text-slate-200">{{ formatDate(player.birthdate) || '—' }}</dd>
            </div>
            <div class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">{{ t('phone') }}</dt>
                <dd class="flex items-center justify-end gap-1.5 font-medium text-slate-800 dark:text-slate-200">
                    <WhatsAppLink :phone="player.phones?.[0]" />
                    <span v-if="player.phones?.[0]" dir="ltr" class="font-mono">{{ formatPhone(player.phones[0]) }}</span>
                    <template v-else>—</template>
                </dd>
            </div>
            <div v-if="contact" class="flex justify-between gap-3">
                <dt class="truncate text-slate-500 dark:text-slate-400">{{ contact.relationship || contact.name }}</dt>
                <dd class="flex items-center justify-end gap-1.5 font-medium text-slate-800 dark:text-slate-200">
                    <span v-if="contact.relationship && contact.name" class="truncate">{{ contact.name }}</span>
                    <WhatsAppLink :phone="(contact.phones || [])[0]" />
                    <span dir="ltr" class="font-mono">{{ formatPhone((contact.phones || [])[0]) }}</span>
                </dd>
            </div>
            <div v-if="player.is_student" class="flex justify-between gap-3">
                <dt class="text-slate-500 dark:text-slate-400">{{ t('job') }}</dt>
                <dd class="text-end font-medium text-slate-800 dark:text-slate-200">{{ t('student') }}</dd>
            </div>
        </dl>
    </aside>
</template>
