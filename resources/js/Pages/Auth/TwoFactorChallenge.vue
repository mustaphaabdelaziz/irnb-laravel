<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    channel: { type: String, required: true }, // app | email | enroll
    canUseEmail: { type: Boolean, default: false },
    canUseApp: { type: Boolean, default: false },
    mailFailed: { type: Boolean, default: false },
    resendIn: { type: Number, default: 0 },
    maskedEmail: { type: String, default: null },
    enroll: { type: Object, default: null }, // { qr: '<svg…>', secret }
});

const useRecovery = ref(false);
const form = useForm({ code: '', recovery_code: '' });
const enrollForm = useForm({ code: '' });

// Countdown before "Send a new code" is allowed again.
const wait = ref(props.resendIn);
watch(() => props.resendIn, (v) => { wait.value = v; });
let timer = null;
onMounted(() => { timer = setInterval(() => { if (wait.value > 0) wait.value--; }, 1000); });
onBeforeUnmount(() => clearInterval(timer));

function submit() {
    form
        .transform((data) => (useRecovery.value ? { recovery_code: data.recovery_code } : { code: data.code }))
        .post(route('two-factor.verify'), { onFinish: () => form.reset() });
}

function submitEnroll() {
    enrollForm.post(route('two-factor.enroll'), { onFinish: () => enrollForm.reset() });
}

function resend() {
    router.post(route('two-factor.resend'), {}, { preserveScroll: true });
}

function toggleRecovery() {
    useRecovery.value = !useRecovery.value;
    form.clearErrors();
}

const linkClass = 'font-semibold text-primary-700 hover:underline disabled:opacity-50 dark:text-primary-300';
</script>

<template>
    <GuestLayout>
        <Head :title="t('two_factor.title')" />

        <h1 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ t('two_factor.title') }}</h1>

        <template v-if="channel === 'enroll'">
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ t('two_factor.enroll_intro') }}</p>
            <!-- Server-drawn SVG (bacon-qr-code), never user input. -->
            <div class="mt-4 flex justify-center rounded-lg bg-white p-3" v-html="enroll.qr" />
            <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">{{ t('two_factor.manual_key') }}</p>
            <p dir="ltr" class="mt-1 select-all break-all rounded bg-slate-100 px-2 py-1 text-center font-mono text-sm dark:bg-slate-800 dark:text-slate-100">{{ enroll.secret }}</p>

            <form class="mt-4" @submit.prevent="submitEnroll">
                <InputLabel for="enroll_code" :value="t('two_factor.code_label')" />
                <TextInput id="enroll_code" v-model="enrollForm.code" class="mt-1 block w-full text-center tracking-widest"
                    inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr" required autofocus />
                <InputError class="mt-2" :message="enrollForm.errors.code" />
                <div class="mt-4 flex justify-end">
                    <PrimaryButton :disabled="enrollForm.processing">{{ t('two_factor.confirm') }}</PrimaryButton>
                </div>
            </form>
        </template>

        <template v-else>
            <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                <template v-if="useRecovery">{{ t('two_factor.recovery_intro') }}</template>
                <template v-else-if="channel === 'email'">{{ t('two_factor.email_intro', { email: maskedEmail }) }}</template>
                <template v-else>{{ t('two_factor.app_intro') }}</template>
            </p>

            <p v-if="mailFailed && channel === 'email' && !useRecovery"
                class="mt-3 rounded bg-rose-50 p-2 text-sm text-rose-700 dark:bg-rose-500/10 dark:text-rose-300">
                {{ t('two_factor.mail_failed') }}
            </p>

            <form class="mt-4" @submit.prevent="submit">
                <template v-if="useRecovery">
                    <InputLabel for="recovery_code" :value="t('two_factor.recovery_label')" />
                    <TextInput id="recovery_code" v-model="form.recovery_code" class="mt-1 block w-full text-center font-mono"
                        dir="ltr" autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus />
                    <InputError class="mt-2" :message="form.errors.recovery_code" />
                </template>
                <template v-else>
                    <InputLabel for="code" :value="t('two_factor.code_label')" />
                    <TextInput id="code" v-model="form.code" class="mt-1 block w-full text-center tracking-widest"
                        inputmode="numeric" autocomplete="one-time-code" maxlength="6" dir="ltr" required autofocus />
                    <InputError class="mt-2" :message="form.errors.code" />
                </template>
                <div class="mt-4 flex justify-end">
                    <PrimaryButton :disabled="form.processing">{{ t('two_factor.verify') }}</PrimaryButton>
                </div>
            </form>

            <div class="mt-6 space-y-2 text-center text-sm">
                <p v-if="channel === 'email' && !useRecovery">
                    <button type="button" :class="linkClass" :disabled="wait > 0" @click="resend">
                        {{ wait > 0 ? t('two_factor.resend_in', { seconds: wait }) : t('two_factor.resend') }}
                    </button>
                </p>
                <p v-if="canUseEmail && !useRecovery">
                    <Link :href="route('two-factor.challenge', { use: 'email' })" :class="linkClass">{{ t('two_factor.use_email') }}</Link>
                </p>
                <p v-if="canUseApp && !useRecovery">
                    <Link :href="route('two-factor.challenge', { use: 'app' })" :class="linkClass">{{ t('two_factor.use_app') }}</Link>
                </p>
                <p>
                    <button type="button" :class="linkClass" @click="toggleRecovery">
                        {{ useRecovery ? t('two_factor.use_code') : t('two_factor.use_recovery') }}
                    </button>
                </p>
            </div>
        </template>

        <p class="mt-6 text-center text-sm">
            <Link :href="route('login')" class="text-gray-500 hover:underline dark:text-gray-400">{{ t('two_factor.back_to_login') }}</Link>
        </p>
    </GuestLayout>
</template>
