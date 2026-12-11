<script setup>
import { computed } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import Icon from '@/Components/Icon.vue';
import { useNavigation } from '@/Composables/useNavigation';
import { mobileTabs } from '@/lib/mobileTabs';

// Phone-only bottom bar: Dashboard · Players · Attendance · Transactions · Menu.
// AppShell mounts it only when useIsPhone() is true.
defineProps({ menuOpen: { type: Boolean, default: false } });
const emit = defineEmits(['menu']);

const { t } = useI18n();
const { sections, url } = useNavigation();
const tabs = computed(() => mobileTabs(sections.value, url.value));

const tabClass = 'flex min-h-14 w-full flex-col items-center justify-center gap-0.5 px-1 text-[0.7rem] font-medium transition-colors';
</script>

<template>
    <nav
        :aria-label="t('phone_ui.tab_bar')"
        class="fixed inset-x-0 bottom-0 z-30 border-t border-slate-200 bg-white/95 pb-[env(safe-area-inset-bottom)] backdrop-blur-xl dark:border-slate-800 dark:bg-slate-900/95 print:hidden"
    >
        <ul class="flex">
            <li v-for="tab in tabs" :key="tab.href" class="min-w-0 flex-1">
                <Link
                    :href="tab.href"
                    :aria-current="tab.active ? 'page' : undefined"
                    :class="[tabClass, tab.active ? 'text-primary-700 dark:text-primary-300' : 'text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200']"
                >
                    <Icon :name="tab.icon" class="text-xl" />
                    <span class="max-w-full truncate">{{ tab.label }}</span>
                </Link>
            </li>
            <li class="min-w-0 flex-1">
                <button
                    type="button"
                    :aria-expanded="menuOpen"
                    :class="[tabClass, menuOpen ? 'text-primary-700 dark:text-primary-300' : 'text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200']"
                    @click="emit('menu')"
                >
                    <Icon name="menu" class="text-xl" />
                    <span class="max-w-full truncate">{{ t('phone_ui.menu') }}</span>
                </button>
            </li>
        </ul>
    </nav>
</template>
