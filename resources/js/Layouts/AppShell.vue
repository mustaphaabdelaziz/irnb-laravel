<script>
// The application frame — sidebar, top bar, flash messages, command palette —
// as Inertia's persistent layout (app.js): it stays mounted while pages change,
// so a click only builds the new page, not ~550 elements of chrome around it.
// Each page still wraps itself in AuthenticatedLayout, which teleports its
// header into #app-page-header and renders the main column.
//
// Module scope: survives the shell remounting after a logout and a new login.
let backupHeartbeat = null;
</script>

<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { Link, usePage, router } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import SidebarLink from '@/Components/SidebarLink.vue';
import SidebarFlyout from '@/Components/Sidebar/SidebarFlyout.vue';
import SidebarSection from '@/Components/Sidebar/SidebarSection.vue';
import CommandPalette from '@/Components/CommandPalette.vue';
import HelpDrawer from '@/Components/Help/HelpDrawer.vue';
import { useNavigation } from '@/Composables/useNavigation.js';
import { useSidebarState } from '@/Composables/useSidebarState.js';
import { isActive } from '@/lib/navigation';
import { useCan } from '@/Composables/useCan.js';
import { useClubIdentity } from '@/Composables/useClubIdentity';
import { PRODUCT_MARK, PRODUCT_NAME, versionLabel } from '@/lib/productBrand';
import FlashMessages from '@/Components/FlashMessages.vue';
import Dropdown from '@/Components/Dropdown.vue';
import DropdownLink from '@/Components/DropdownLink.vue';
import Icon from '@/Components/Icon.vue';
import ThemeToggle from '@/Components/ThemeToggle.vue';
import MobileTabBar from '@/Components/MobileTabBar.vue';
import { useIsPhone } from '@/Composables/useIsPhone';
import { useInstallPrompt } from '@/Composables/useInstallPrompt';

const { t, locale: i18nLocale } = useI18n();
const page = usePage();
const { installed } = useInstallPrompt();
const { isSuperadmin } = useCan();
const { sections, url } = useNavigation();
const { isOpen, toggleSection, compact, toggleNarrow } = useSidebarState();

const mobileMenuOpen = ref(false);
const isPhone = useIsPhone();
const paletteOpen = ref(false);
const helpOpen = ref(false);
const shortcutHint = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/i.test(navigator.platform) ? '⌘K' : 'Ctrl K';

// The shell outlives each page, so its menus would stay open on the next one.
const stopClosingOnNavigate = router.on('navigate', () => {
    mobileMenuOpen.value = false;
    paletteOpen.value = false;
});
onUnmounted(stopClosingOnNavigate);

// A page header with many controls makes the bar taller than one row. It grows
// to show them, and then scrolls away: stuck, it would cover half a phone screen.
const TOP_BAR_STICKY_MAX = 96;
const topBar = ref(null);
const topBarTall = ref(false);
const topBarObserver = new ResizeObserver(() => {
    const height = topBar.value?.offsetHeight ?? 0;
    topBarTall.value = height > TOP_BAR_STICKY_MAX;
    // Shared with the player page tab bar, which sticks right under this bar (spec 2026-12-20 §2): 0 once the bar scrolls away.
    document.documentElement.style.setProperty('--app-top-bar-h', topBarTall.value ? '0px' : `${height}px`);
});
onMounted(() => topBarObserver.observe(topBar.value));
onUnmounted(() => {
    topBarObserver.disconnect();
    document.documentElement.style.removeProperty('--app-top-bar-h');
});

// A desktop app only runs when it is open, and there is no scheduler. So the
// automatic backup is driven from here: once per app launch, then every 30
// minutes while the window stays open. The server decides whether one is
// actually due — this just knocks on the door.
function tickBackup(trigger) {
    window.axios.post('/backups/tick', { trigger }).catch(() => {});
}

function stopBackupHeartbeat() {
    if (backupHeartbeat !== null) {
        clearInterval(backupHeartbeat);
        backupHeartbeat = null;
    }
}

onMounted(() => {
    if (!isDesktop.value || !isSuperadmin.value) {
        // The interval is module-scoped so it survives the shell remounting after a
        // new login — but that means it also survives a change of USER. A superadmin
        // logging out and someone else logging in happens without a full page reload, so
        // an interval started for the superadmin would keep POSTing /backups/tick every
        // 30 minutes as a user who is not allowed to, collecting a 403 that .catch()
        // swallows. Tear it down when the gate that opened it no longer holds.
        stopBackupHeartbeat();

        return;
    }

    // sessionStorage is cleared when the Electron window closes, so this fires
    // exactly once per app launch — not on every Inertia navigation.
    if (!sessionStorage.getItem('backupLaunchTick')) {
        sessionStorage.setItem('backupLaunchTick', '1');
        tickBackup('launch');
    }

    if (backupHeartbeat === null) {
        backupHeartbeat = setInterval(() => tickBackup('heartbeat'), 30 * 60 * 1000);
    }
});

const user = computed(() => page.props.auth.user);
const impersonator = computed(() => page.props.auth.impersonator ?? null);
const isAdmin = computed(() => page.props.auth?.isAdmin ?? false);
const isDesktop = computed(() => page.props.isDesktop ?? false);
const currentLocale = computed(() => page.props.locale || 'en');
const { appName, appShortName } = useClubIdentity();
const appLogo = computed(() => page.props.branding?.logo ?? null);
const appVersion = computed(() => versionLabel(page.props.appVersion));

const userInitial = computed(() => (user.value?.firstname || user.value?.name || '?').charAt(0).toUpperCase());
const userRole = computed(() => (isAdmin.value ? t('administrator') : t('user')));

const locales = [
    { code: 'ar', label: 'ع' },
    { code: 'fr', label: 'FR' },
    { code: 'en', label: 'EN' },
];

function switchLocale(code) {
    if (code === currentLocale.value) return;
    // This GET changes server state, so drop prefetched pages: they carry the old locale and would flip the UI back.
    router.flushAll();
    router.get(route('lang.switch', { locale: code }), {}, {
        preserveState: false,
        onSuccess: () => {
            i18nLocale.value = code;
            document.documentElement.lang = code;
            document.documentElement.dir = code === 'ar' ? 'rtl' : 'ltr';
        },
    });
}
</script>

<template>
    <div class="min-h-screen bg-slate-50 dark:bg-slate-950 print:bg-white">
        <FlashMessages />
        <CommandPalette v-model:open="paletteOpen" :sections="sections" />
        <HelpDrawer v-model:open="helpOpen" />

        <!-- Mobile overlay -->
        <div
            v-if="mobileMenuOpen"
            class="fixed inset-0 z-40 bg-slate-900/60 backdrop-blur-sm dark:bg-black/70 lg:hidden"
            @click="mobileMenuOpen = false"
        />

        <!-- ===== SIDEBAR ===== -->
        <aside
            data-help="sidebar"
            class="fixed inset-y-0 start-0 z-50 flex flex-col border-e border-slate-200 bg-white text-slate-700 transition-[width,transform] duration-200 ease-out motion-reduce:transition-none dark:border-slate-800 dark:bg-slate-900 dark:text-slate-300 print:hidden"
            :class="[
                compact ? 'w-16' : 'w-64',
                mobileMenuOpen ? 'translate-x-0' : 'max-lg:-translate-x-full max-lg:rtl:translate-x-full',
            ]"
        >
            <!-- Crest -->
            <div
                class="flex h-16 shrink-0 items-center border-b border-slate-200 dark:border-slate-800"
                :class="compact ? 'justify-center px-0' : 'gap-3 px-5'"
            >
                <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl">
                    <img v-if="appLogo" :src="appLogo" :alt="appShortName" class="h-full w-full object-contain" />
                    <template v-else>
                        <img :src="PRODUCT_MARK.light" :alt="appShortName" class="h-full w-full object-contain dark:hidden" />
                        <img :src="PRODUCT_MARK.dark" :alt="appShortName" class="hidden h-full w-full object-contain dark:block" />
                    </template>
                </div>
                <div v-if="!compact" class="min-w-0">
                    <p class="truncate text-sm font-bold text-slate-900 dark:text-slate-100">{{ appShortName }}</p>
                    <p class="eyebrow truncate !text-[0.65rem] text-slate-400">{{ t('club_management') }}</p>
                </div>
            </div>

            <!-- Navigation -->
            <nav class="flex-1 space-y-1 overflow-y-auto py-4" :class="compact ? 'px-2' : 'px-3'">
                <template v-if="!compact">
                    <button
                        type="button"
                        class="mb-2 flex w-full items-center gap-3 rounded-xl border border-slate-200 bg-slate-50 px-3 py-2 text-sm text-slate-400 transition-colors hover:border-slate-300 hover:text-slate-600 dark:border-slate-800 dark:bg-slate-800/50 dark:hover:border-slate-700 dark:hover:text-slate-300"
                        @click="paletteOpen = true"
                    >
                        <Icon name="search" class="shrink-0 text-base" />
                        <span class="flex-1 text-start">{{ t('nav.search') }}</span>
                        <kbd class="rounded border border-slate-200 px-1.5 font-sans text-[0.65rem] font-semibold dark:border-slate-700" dir="ltr">{{ shortcutHint }}</kbd>
                    </button>
                    <template v-for="section in sections" :key="section.key">
                        <template v-if="section.standalone">
                            <SidebarLink
                                v-for="item in section.items"
                                :key="item.href"
                                :href="item.href"
                                :active="isActive(item, url)"
                                :icon="item.icon"
                                :badge="item.badge"
                            >{{ item.label }}</SidebarLink>
                        </template>
                        <SidebarSection
                            v-else
                            :data-help="section.key === 'members' ? 'nav-members' : null"
                            :section="section"
                            :url="url"
                            :user-open="isOpen(section.key)"
                            @toggle="toggleSection"
                        />
                    </template>
                </template>
                <template v-else>
                    <button
                        type="button"
                        class="mb-2 flex w-full items-center justify-center rounded-xl p-1.5 text-slate-500 transition-colors hover:bg-slate-100 dark:text-slate-400 dark:hover:bg-slate-800"
                        :title="t('nav.search')"
                        :aria-label="t('nav.search')"
                        @click="paletteOpen = true"
                    >
                        <span class="flex h-7 w-7 items-center justify-center text-[1.05rem]"><Icon name="search" /></span>
                    </button>
                    <template v-for="section in sections" :key="section.key">
                        <template v-if="section.standalone">
                            <SidebarLink
                                v-for="item in section.items"
                                :key="item.href"
                                :href="item.href"
                                :active="isActive(item, url)"
                                :icon="item.icon"
                                :badge="item.badge"
                                :title="item.label"
                                icon-only
                            >{{ item.label }}</SidebarLink>
                        </template>
                        <SidebarFlyout v-else :section="section" :url="url" />
                    </template>
                </template>
            </nav>

            <!-- Footer: user + language -->
            <div class="shrink-0 space-y-3 border-t border-slate-200 p-3 dark:border-slate-800" :class="compact ? 'px-2' : ''">
                <Link
                    data-help="sidebar-profile"
                    :href="route('profile.edit')"
                    class="flex items-center rounded-xl p-2 transition-colors hover:bg-slate-100 dark:hover:bg-slate-800"
                    :class="compact ? 'justify-center' : 'gap-3'"
                    :title="compact ? (user?.firstname || user?.name) : null"
                >
                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-gradient-to-br from-primary-500 to-primary-600 text-sm font-bold text-white ring-1 ring-inset ring-primary-400/40">{{ userInitial }}</span>
                    <span v-if="!compact" class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-semibold text-slate-900 dark:text-slate-100">{{ user?.firstname || user?.name }}</span>
                        <span class="block truncate text-xs text-slate-500 dark:text-slate-400">{{ userRole }}</span>
                    </span>
                </Link>
                <div class="flex items-center gap-2" :class="compact ? 'flex-col' : ''">
                    <div data-help="language-switch" class="flex flex-1 items-center gap-1 rounded-xl bg-slate-100 p-1 dark:bg-slate-800" :class="compact ? 'w-full flex-col' : ''">
                        <button
                            v-for="loc in locales"
                            :key="loc.code"
                            @click="switchLocale(loc.code)"
                            class="flex-1 rounded-lg py-1.5 text-xs font-bold transition-colors"
                            :class="[compact ? 'w-full' : '', currentLocale === loc.code ? 'bg-primary-600 text-white shadow-sm' : 'text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200']"
                        >{{ loc.label }}</button>
                    </div>
                    <!-- Desktop-width only: the mobile drawer is always wide. -->
                    <button
                        type="button"
                        class="hidden shrink-0 items-center justify-center rounded-xl p-2 text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-700 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-200 lg:flex"
                        :title="compact ? t('nav.expand_sidebar') : t('nav.collapse_sidebar')"
                        :aria-label="compact ? t('nav.expand_sidebar') : t('nav.collapse_sidebar')"
                        @click="toggleNarrow"
                    >
                        <!-- Chevron points toward the inline start to collapse, the end to expand. -->
                        <Icon
                            name="chevron"
                            class="text-base transition-transform duration-200 motion-reduce:transition-none"
                            :class="compact ? '-rotate-90 rtl:rotate-90' : 'rotate-90 rtl:-rotate-90'"
                        />
                    </button>
                </div>
                <!-- The product under the club's own name. -->
                <div class="text-center" :title="compact ? [PRODUCT_NAME, appVersion].filter(Boolean).join(' ') : null">
                    <p class="flex items-center justify-center gap-1.5 text-[0.65rem] font-bold tracking-wider text-slate-400 dark:text-slate-500">
                        <img :src="PRODUCT_MARK.light" alt="" class="h-4 w-4 object-contain dark:hidden" />
                        <img :src="PRODUCT_MARK.dark" alt="" class="hidden h-4 w-4 object-contain dark:block" />
                        <span v-if="!compact">{{ PRODUCT_NAME }}</span>
                    </p>
                    <!-- Always shown, the narrow sidebar included, so anyone can read off the release. -->
                    <p v-if="appVersion" dir="ltr" class="mt-0.5 whitespace-nowrap tabular-nums text-slate-400 dark:text-slate-500" :class="compact ? 'text-[0.55rem]' : 'text-[0.6rem]'">{{ compact ? page.props.appVersion : appVersion }}</p>
                </div>
            </div>
        </aside>

        <!-- ===== MAIN ===== -->
        <div class="transition-[margin] duration-200 ease-out motion-reduce:transition-none max-md:pb-[calc(3.5rem+env(safe-area-inset-bottom))] print:ms-0 print:pb-0" :class="compact ? 'lg:ms-16' : 'lg:ms-64'">
            <!-- "Log in as": always visible, with the way back to the admin's own account. -->
            <div v-if="impersonator" data-help="impersonate-banner" class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 bg-amber-500 px-4 py-2 text-sm font-medium text-amber-950 print:hidden" role="status">
                <span>{{ t('impersonate.banner', { user: user?.name, admin: impersonator.name }) }}</span>
                <Link :href="route('impersonate.leave')" method="post" as="button" data-help="impersonate-leave" class="rounded-md bg-amber-950/90 px-3 py-1 text-xs font-semibold text-amber-50 hover:bg-amber-950">
                    {{ t('impersonate.leave') }}
                </Link>
            </div>
            <header ref="topBar" :class="topBarTall ? 'relative items-start' : 'sticky top-0 items-center'" class="z-30 flex min-h-16 flex-wrap gap-x-3 border-b border-slate-200/80 bg-white/75 px-4 py-1 backdrop-blur-xl dark:border-slate-800/80 dark:bg-slate-900/75 sm:flex-nowrap sm:px-6 print:static print:border-0 print:shadow-none">
                <button
                    @click="mobileMenuOpen = !mobileMenuOpen"
                    class="-ms-1 rounded-lg p-2 text-xl text-slate-500 transition-colors hover:bg-slate-100 hover:text-slate-700 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-slate-200 lg:hidden print:hidden"
                    :aria-label="t('toggle_menu')"
                >
                    <Icon name="menu" />
                </button>

                <!-- Each page's header, teleported in by AuthenticatedLayout. On a phone a header
                     with controls takes its own row: beside the bar's buttons it has 171 of
                     375 px, and they would run over them. A lone title stays on the row. -->
                <div
                    id="app-page-header"
                    class="min-w-0 flex-1 max-sm:has-[a,button,input,select]:order-last max-sm:has-[a,button,input,select]:basis-full max-sm:has-[a,button,input,select]:pb-1"
                />

                <button
                    type="button"
                    data-help="help-button"
                    class="ms-auto flex h-9 w-9 items-center justify-center rounded-lg text-lg text-slate-500 transition-colors hover:bg-slate-100 hover:text-primary-700 dark:text-slate-400 dark:hover:bg-slate-800 dark:hover:text-primary-300 sm:ms-0 print:hidden"
                    :title="t('help.this_page')"
                    :aria-label="t('help.this_page')"
                    @click="helpOpen = true"
                >
                    <Icon name="help" />
                </button>

                <ThemeToggle data-help="theme-toggle" class="print:hidden" />

                <a :href="route('home')" target="_blank" class="hidden rounded-lg p-2 text-lg text-slate-400 transition-colors hover:bg-slate-100 hover:text-slate-600 dark:hover:bg-slate-800 dark:hover:text-slate-200 sm:block print:hidden" :title="t('home')">
                    <Icon name="external" />
                </a>

                <Dropdown align="right" width="48" class="print:hidden">
                    <template #trigger>
                        <button class="flex items-center gap-2 rounded-full p-1 pe-2 transition-colors hover:bg-slate-100 dark:hover:bg-slate-800">
                            <span class="flex h-8 w-8 items-center justify-center rounded-full bg-gradient-to-br from-primary-500 to-primary-600 text-sm font-bold text-white ring-1 ring-inset ring-primary-400/40">{{ userInitial }}</span>
                            <span class="hidden text-sm font-medium text-slate-700 dark:text-slate-200 sm:inline">{{ user?.firstname || user?.name }}</span>
                            <Icon name="chevron" class="text-base text-slate-400" />
                        </button>
                    </template>
                    <template #content>
                        <DropdownLink :href="route('profile.edit')">{{ t('profile') }}</DropdownLink>
                        <DropdownLink :href="route('profile.activity')">{{ t('activity.my_title') }}</DropdownLink>
                        <DropdownLink v-if="!isDesktop && !installed" :href="route('install')">{{ t('install.button') }}</DropdownLink>
                        <DropdownLink :href="route('logout')" method="post" as="button">{{ t('logout') }}</DropdownLink>
                    </template>
                </Dropdown>
            </header>

            <!-- The page (its AuthenticatedLayout renders the <main> column). -->
            <slot />
        </div>

        <MobileTabBar v-if="isPhone" :menu-open="mobileMenuOpen" @menu="mobileMenuOpen = !mobileMenuOpen" />
    </div>
</template>
