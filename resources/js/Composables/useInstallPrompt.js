import { computed, readonly, ref } from 'vue';
import { installPlatform } from '@/lib/installPlatform';

const deferred = ref(null);
const installed = ref(false);

if (typeof window !== 'undefined') {
    const standalone = window.matchMedia?.('(display-mode: standalone)');
    installed.value = Boolean(standalone?.matches || window.navigator.standalone);
    standalone?.addEventListener?.('change', (e) => { installed.value = e.matches; });
    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        deferred.value = event;
    });
    window.addEventListener('appinstalled', () => {
        installed.value = true;
        deferred.value = null;
    });
}

const platform = typeof navigator !== 'undefined' ? installPlatform(navigator.userAgent, navigator.maxTouchPoints) : 'desktop';
const canPrompt = computed(() => deferred.value !== null);

export function useInstallPrompt() {
    async function promptInstall() {
        if (!deferred.value) return 'unavailable';
        deferred.value.prompt();
        const { outcome } = await deferred.value.userChoice;
        deferred.value = null;
        return outcome;
    }
    return { canPrompt, installed: readonly(installed), platform, promptInstall };
}
