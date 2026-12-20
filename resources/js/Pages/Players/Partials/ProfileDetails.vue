<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import PlayerFieldRow from '@/Components/PlayerFieldRow.vue';
import WhatsAppLink from '@/Components/WhatsAppLink.vue';
import { formatPhone } from '@/lib/phone';
import RegistrationsSection from '@/Pages/Players/Partials/RegistrationsSection.vue';
import FamilySection from '@/Pages/Players/Partials/FamilySection.vue';

// The Profile tab (spec 2026-12-20 §2): the full personal details, moved unchanged
// from the old «المعلومات الأساسية» card, the branch registrations and the family.
const props = defineProps({
    player: { type: Object, required: true },
    membershipId: { type: String, default: '' },
    playerGroups: { type: [Object, Array], default: () => ({}) },
    playerStatuses: { type: Array, default: () => [] },
    formatDate: { type: Function, required: true },
    formatPlainDate: { type: Function, required: true },
});
const { t } = useI18n();

// Only translate a known value — an unexpected gender string (legacy data,
// a future value the interface hasn't been taught yet) is shown as-is
// rather than silently rendered blank by an unmatched t() key.
const genderLabel = computed(() => {
    const g = (props.player?.gender || '').toLowerCase();

    return ['male', 'female'].includes(g) ? t(g) : props.player?.gender;
});
</script>

<template>
    <div class="space-y-6">
        <!-- Personal info -->
        <div class="rounded-2xl bg-white dark:bg-slate-900 p-6 shadow-sm ring-1 ring-slate-200 dark:ring-slate-800">
            <h2 class="text-base font-semibold text-slate-900 dark:text-slate-100">{{ t('basic_info') }}</h2>
            <dl class="mt-5 grid grid-cols-1 gap-x-6 gap-y-4 sm:grid-cols-2">
                <PlayerFieldRow icon="idcard" :label="t('membership_id')" :value="membershipId" mono />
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

        <!-- Family situation: father, mother, parents (owner 2026-12-18) -->
        <FamilySection :player="player" />
    </div>
</template>
