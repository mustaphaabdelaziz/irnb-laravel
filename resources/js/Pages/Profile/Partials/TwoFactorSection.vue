<script setup>
import IconButton from '@/Components/IconButton.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PasswordInput from '@/Components/PasswordInput.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import PhoneCardList from '@/Components/PhoneCardList.vue';
import TextInput from '@/Components/TextInput.vue';
import { useIsPhone } from '@/Composables/useIsPhone';
import { router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

const { t, locale } = useI18n();
const isPhone = useIsPhone();

const props = defineProps({
    twoFactor: { type: Object, required: true },
    recoveryCodes: { type: Array, default: null },
});

const confirmForm = useForm({ code: '' });
const recoveryForm = useForm({ password: '' });
const askPassword = ref(false);
const copied = ref(false);

const opts = { preserveScroll: true };

function setMethod(method) {
    router.post(route('profile.two-factor.method'), { method }, opts);
}
function startApp() {
    router.post(route('profile.two-factor.app.start'), {}, opts);
}
function cancelApp() {
    router.delete(route('profile.two-factor.app.cancel'), opts);
}
function confirmApp() {
    confirmForm.post(route('profile.two-factor.app.confirm'), { ...opts, onFinish: () => confirmForm.reset() });
}
function newCodes() {
    recoveryForm.post(route('profile.two-factor.recovery-codes'), {
        ...opts,
        onSuccess: () => { askPassword.value = false; },
        onFinish: () => recoveryForm.reset(),
    });
}
function removeDevice(id) {
    router.delete(route('profile.two-factor.devices.destroy', id), opts);
}
function removeOthers() {
    router.delete(route('profile.two-factor.devices.destroy-others'), opts);
}
async function copyCodes() {
    await navigator.clipboard?.writeText(props.recoveryCodes.join('\n'));
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 2000);
}
function printCodes() {
    window.print();
}
function when(iso) {
    return iso ? new Date(iso).toLocaleString(locale.value) : '-';
}

const linkClass = 'text-sm font-semibold text-primary-700 hover:underline dark:text-primary-300';
</script>

<template>
    <section data-help="two-factor-section" class="space-y-8">
        <header>
            <h2 class="text-lg font-medium text-gray-900 dark:text-gray-100">{{ t('two_factor.security.title') }}</h2>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ t('two_factor.security.hint') }}</p>
        </header>

        <!-- Method -->
        <div data-help="two-factor-method">
            <p class="text-sm font-medium text-gray-700 dark:text-gray-200">{{ t('two_factor.security.method_label') }}</p>
            <div class="mt-2 space-y-2">
                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input type="radio" name="two_factor_method" :checked="twoFactor.channel === 'email'"
                        :disabled="!twoFactor.hasRealEmail" @change="setMethod('email')" />
                    {{ t('two_factor.security.method_email') }}
                </label>
                <p v-if="!twoFactor.hasRealEmail" class="ms-6 text-xs text-amber-700 dark:text-amber-300">{{ t('two_factor.security.email_unavailable') }}</p>
                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <input type="radio" name="two_factor_method" :checked="twoFactor.channel === 'app'"
                        :disabled="!twoFactor.appConfirmed" @change="setMethod('app')" />
                    {{ t('two_factor.security.method_app') }}
                </label>
            </div>

            <div class="mt-3">
                <button v-if="!twoFactor.setup" type="button" :class="linkClass" data-help="two-factor-app-setup" @click="startApp">
                    {{ twoFactor.appConfirmed ? t('two_factor.security.app_redo') : t('two_factor.security.app_setup') }}
                </button>
            </div>

            <div v-if="twoFactor.setup" class="mt-4 max-w-sm rounded-lg border border-slate-200 p-4 dark:border-slate-700">
                <p class="text-sm text-gray-600 dark:text-gray-300">{{ t('two_factor.security.app_setup_intro') }}</p>
                <!-- Server-drawn SVG (bacon-qr-code), never user input. -->
                <div class="mt-3 flex justify-center rounded bg-white p-3" v-html="twoFactor.setup.qr" />
                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ t('two_factor.security.manual_key') }}</p>
                <p dir="ltr" class="mt-1 select-all break-all rounded bg-slate-100 px-2 py-1 text-center font-mono text-sm dark:bg-slate-800 dark:text-slate-100">{{ twoFactor.setup.secret }}</p>
                <form class="mt-3" @submit.prevent="confirmApp">
                    <InputLabel for="two_factor_setup_code" :value="t('two_factor.security.code_label')" />
                    <TextInput id="two_factor_setup_code" v-model="confirmForm.code" class="mt-1 block w-full text-center tracking-widest"
                        inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr" required />
                    <InputError class="mt-2" :message="confirmForm.errors.code" />
                    <div class="mt-3 flex items-center gap-4">
                        <PrimaryButton :disabled="confirmForm.processing">{{ t('two_factor.security.confirm') }}</PrimaryButton>
                        <button type="button" :class="linkClass" @click="cancelApp">{{ t('two_factor.security.cancel') }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Recovery codes -->
        <div data-help="two-factor-recovery">
            <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ t('two_factor.security.recovery_title') }}</h3>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ t('two_factor.security.recovery_hint') }}</p>

            <div v-if="recoveryCodes?.length" class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-4 dark:border-amber-500/40 dark:bg-amber-500/10">
                <p class="text-sm font-medium text-amber-800 dark:text-amber-200">{{ t('two_factor.security.recovery_save_now') }}</p>
                <ul dir="ltr" class="mt-3 grid grid-cols-1 gap-1 font-mono text-sm text-slate-900 sm:grid-cols-2 dark:text-slate-100">
                    <li v-for="code in recoveryCodes" :key="code">{{ code }}</li>
                </ul>
                <div class="mt-3 flex gap-4">
                    <button type="button" :class="linkClass" @click="copyCodes">{{ copied ? t('two_factor.security.copied') : t('two_factor.security.copy') }}</button>
                    <button type="button" :class="linkClass" @click="printCodes">{{ t('two_factor.security.print') }}</button>
                </div>
            </div>

            <p v-else class="mt-2 text-sm" :class="twoFactor.recoveryLeft ? 'text-gray-600 dark:text-gray-300' : 'text-amber-700 dark:text-amber-300'">
                {{ twoFactor.recoveryLeft ? t('two_factor.security.recovery_left', { count: twoFactor.recoveryLeft }) : t('two_factor.security.recovery_none') }}
            </p>

            <div class="mt-3">
                <button v-if="!askPassword" type="button" :class="linkClass" @click="askPassword = true">{{ t('two_factor.security.recovery_new') }}</button>
                <form v-else class="max-w-sm" @submit.prevent="newCodes">
                    <InputLabel for="two_factor_password" :value="t('two_factor.security.password_label')" />
                    <PasswordInput id="two_factor_password" v-model="recoveryForm.password" class="mt-1 block w-full" autocomplete="current-password" />
                    <InputError class="mt-2" :message="recoveryForm.errors.password" />
                    <div class="mt-3 flex items-center gap-4">
                        <PrimaryButton :disabled="recoveryForm.processing">{{ t('two_factor.security.recovery_new') }}</PrimaryButton>
                        <button type="button" :class="linkClass" @click="askPassword = false">{{ t('two_factor.security.cancel') }}</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- Trusted devices -->
        <div data-help="two-factor-devices">
            <h3 class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ t('two_factor.security.devices_title') }}</h3>
            <p v-if="!twoFactor.devices.length" class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ t('two_factor.security.devices_empty') }}</p>
            <!-- Phones: one card per device (PhoneCardList), same pattern as the players list -->
            <PhoneCardList v-else-if="isPhone" :items="twoFactor.devices" bare class="-mx-4 mt-2">
                <template #title="{ item: d }">
                    <span dir="ltr">{{ d.label }}</span>
                    <span v-if="d.current" class="ms-2 rounded bg-emerald-100 px-1.5 py-0.5 text-xs font-normal text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300">{{ t('two_factor.security.device_this') }}</span>
                </template>
                <template #meta="{ item: d }">
                    <span>{{ t('two_factor.security.col_ip') }}: <span dir="ltr">{{ d.ip || '-' }}</span></span>
                    <span class="basis-full">{{ t('two_factor.security.col_last_used') }}: {{ when(d.last_used_at) }}</span>
                    <span class="basis-full">{{ t('two_factor.security.col_expires') }}: {{ when(d.expires_at) }}</span>
                </template>
                <template #actions="{ item: d }">
                    <IconButton icon="trash" :label="t('two_factor.security.device_remove')" variant="danger" plain size="sm" icon-only @click="removeDevice(d.id)" />
                </template>
            </PhoneCardList>
            <div v-else class="mt-2 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="text-start text-xs uppercase text-slate-500 dark:text-slate-400">
                            <th class="py-2 pe-4 text-start">{{ t('two_factor.security.col_device') }}</th>
                            <th class="py-2 pe-4 text-start">{{ t('two_factor.security.col_ip') }}</th>
                            <th class="py-2 pe-4 text-start">{{ t('two_factor.security.col_last_used') }}</th>
                            <th class="py-2 pe-4 text-start">{{ t('two_factor.security.col_expires') }}</th>
                            <th class="py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                        <tr v-for="d in twoFactor.devices" :key="d.id" class="text-slate-700 dark:text-slate-200">
                            <td class="py-2 pe-4">
                                <span dir="ltr">{{ d.label }}</span>
                                <span v-if="d.current" class="ms-2 rounded bg-emerald-100 px-1.5 py-0.5 text-xs text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300">{{ t('two_factor.security.device_this') }}</span>
                            </td>
                            <td class="py-2 pe-4" dir="ltr">{{ d.ip || '-' }}</td>
                            <td class="py-2 pe-4">{{ when(d.last_used_at) }}</td>
                            <td class="py-2 pe-4">{{ when(d.expires_at) }}</td>
                            <td class="py-2 text-end">
                                <button type="button" class="text-sm font-semibold text-rose-700 hover:underline dark:text-rose-300" @click="removeDevice(d.id)">{{ t('two_factor.security.device_remove') }}</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <button v-if="twoFactor.devices.some((d) => !d.current)" type="button" class="mt-3 text-sm font-semibold text-rose-700 hover:underline dark:text-rose-300" @click="removeOthers">
                {{ t('two_factor.security.devices_remove_others') }}
            </button>
        </div>
    </section>
</template>
