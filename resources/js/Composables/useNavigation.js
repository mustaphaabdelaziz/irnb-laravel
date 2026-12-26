import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';
import { useCan } from '@/Composables/useCan.js';
import { visibleSections } from '@/lib/navigation';
import { REPORT_CATEGORY_ICONS, REPORT_CATEGORY_MODULES } from '@/lib/reportCategories';

// The one menu definition, shared by the sidebar (wide and narrow) and the
// quick search, so a page can never be listed in one and missing in the other.
// Every item declares the `module` that gates it (see lib/navigation.js).
export function useNavigation() {
    const { t } = useI18n();
    const page = usePage();
    const { can, isSuperadmin } = useCan();

    const url = computed(() => page.url ?? '');

    const sections = computed(() => {
        const pendingApprovals = page.props.pendingApprovals ?? 0;
        const categoryMoves = page.props.categoryMovesCount ?? 0;

        const raw = [
            { key: 'dashboard', standalone: true, items: [
                { label: t('dashboard'), href: '/dashboard', icon: 'dashboard', prefix: '/dashboard', always: true },
            ] },
            { key: 'members', label: t('nav_members'), icon: 'players', items: [
                { label: t('players'), href: '/players', icon: 'players', prefix: '/players', match: /^\/players(?!\/category-moves)/, module: 'players' },
                { label: t('category_moves.title'), href: '/players/category-moves', icon: 'categories', prefix: '/players/category-moves', module: 'players', action: 'edit', badge: categoryMoves || null },
                // Subscriptions and Handouts share one entry (tabs on the page); either right shows it.
                { label: t('subscriptions'), href: can('subscriptions', 'view') ? '/subscriptions' : '/handouts', icon: 'subscriptions',
                    prefix: '/subscriptions', match: /^\/(subscriptions|handouts)(\/|\?|$)/, modules: ['subscriptions', 'handouts'] },
                { label: t('attendance'), href: '/attendance', icon: 'calendar', prefix: '/attendance', module: 'attendance' },
                { label: t('coaches'), href: '/coaches', icon: 'members', prefix: '/coaches', module: 'coaches' },
            ] },
            { key: 'competitions', label: t('nav.competitions'), icon: 'flag', items: [
                { label: t('games'), href: '/games', icon: 'calendar', prefix: '/games', match: /^\/games(?!\/stats)/, module: 'games' },
                { label: t('comp.stats.title'), href: '/games/stats', icon: 'clipboard', prefix: '/games/stats', module: 'games' },
                { label: t('teams'), href: '/teams', icon: 'players', prefix: '/teams', module: 'teams' },
                { label: t('competitions'), href: '/competitions', icon: 'flag', prefix: '/competitions', module: 'competitions' },
            ] },
            { key: 'finance', label: t('nav_finance'), icon: 'money', items: [
                { label: t('transactions'), href: '/transactions', icon: 'transactions', prefix: '/transactions', module: 'transactions' },
                { label: t('payment_orders'), href: '/payment-orders', icon: 'document', prefix: '/payment-orders', module: 'payment_orders' },
                { label: t('purchase_orders'), href: '/purchase-orders', icon: 'clipboard', prefix: '/purchase-orders', module: 'purchase_orders' },
                { label: t('services'), href: '/services', icon: 'bus', prefix: '/services', module: 'services' },
                { label: t('receipts.verify_title'), href: '/receipts/verify', icon: 'check', prefix: '/receipts/verify', module: 'transactions' },
                { label: t('cash_registers'), href: '/finance/registers', icon: 'wallet', prefix: '/finance/registers', module: 'finance' },
                // Not highlighted on the Caisses page, which has its own entry.
                { label: t('finance'), href: '/finance', icon: 'money', prefix: '/finance', match: /^\/finance(?!\/registers)/, module: 'finance' },
            ] },
            { key: 'equipment', label: t('nav_equipment'), icon: 'equipment', items: [
                { label: t('equipments'), href: '/equipment/catalogs', icon: 'equipment', prefix: '/equipment/catalogs', module: 'equipment' },
                { label: t('equipment_out'), href: '/equipment/out', icon: 'box', prefix: '/equipment/out', module: 'equipment' },
                { label: t('inventory'), href: '/equipment/stocktake', icon: 'clipboard', prefix: '/equipment/stocktake', module: 'inventory' },
            ] },
            { key: 'board', label: t('nav.board_of_directors'), icon: 'board', items: [
                { label: t('nav.board_overview'), href: '/board', icon: 'board', prefix: '/board', exact: true, module: 'board' },
                { label: t('board_members'), href: '/board/members', icon: 'members', prefix: '/board/members', module: 'board' },
                { label: t('calendar'), href: '/board/calendar', icon: 'calendar', prefix: '/board/calendar', module: 'board' },
                { label: t('meetings'), href: '/board/meetings', icon: 'clipboard', prefix: '/board/meetings', module: 'board' },
                { label: t('tasks'), href: '/board/tasks', icon: 'task', prefix: '/board/tasks', module: 'board' },
            ] },
            // The board's secretariat (الأمانة): mail register and mission orders.
            { key: 'secretariat', label: t('nav.secretariat'), icon: 'mail', items: [
                { label: t('mail'), href: '/mail', icon: 'mail', prefix: '/mail', module: 'mail' },
                { label: t('missions'), href: '/missions', icon: 'send', prefix: '/missions', module: 'missions' },
            ] },
            { key: 'social', label: t('nav.social'), icon: 'heart', items: [
                { label: t('activities'), href: '/activities', icon: 'heart', prefix: '/activities', module: 'activities' },
                { label: t('literary_reports'), href: '/literary-reports', icon: 'document', prefix: '/literary-reports', module: 'literary_reports' },
            ] },
            // Each category shows when any module behind its reports is viewable;
            // the overview when any category does.
            { key: 'reports', label: t('reports.title'), icon: 'chart', items: [
                { label: t('reports.overview'), href: '/reports', icon: 'chart', prefix: '/reports', exact: true,
                    modules: [...new Set(Object.values(REPORT_CATEGORY_MODULES).flat())] },
                ...Object.entries(REPORT_CATEGORY_MODULES).map(([key, modules]) => ({
                    label: t(`reports.category.${key}.title`), href: `/reports/${key}`, icon: REPORT_CATEGORY_ICONS[key],
                    prefix: `/reports/${key}`, modules,
                })),
            ] },
            { key: 'config', label: t('nav.config'), icon: 'wrench', items: [
                { label: t('categories'), href: '/categories', icon: 'categories', prefix: '/categories', module: 'categories' },
                { label: t('branches'), href: '/branches', icon: 'categories', prefix: '/branches', module: 'branches' },
                { label: t('positions'), href: '/positions', icon: 'positions', prefix: '/positions', module: 'positions' },
                { label: t('player_statuses'), href: '/player-statuses', icon: 'positions', prefix: '/player-statuses', module: 'player_statuses' },
                { label: t('document_types'), href: '/document-types', icon: 'document', prefix: '/document-types', module: 'document_types' },
                { label: t('jobs'), href: '/jobs', icon: 'jobs', prefix: '/jobs', module: 'jobs' },
                { label: t('board_roles'), href: '/board-roles', icon: 'board', prefix: '/board-roles', module: 'board_roles' },
                { label: t('board_committees'), href: '/board-committees', icon: 'board', prefix: '/board-committees', module: 'board_committees' },
                { label: t('equipment_categories'), href: '/equipment-categories', icon: 'equipment', prefix: '/equipment-categories', module: 'equipment_categories' },
                { label: t('storage_locations'), href: '/storage-locations', icon: 'location', prefix: '/storage-locations', module: 'storage_locations' },
                { label: t('game_formats'), href: '/game-formats', icon: 'positions', prefix: '/game-formats', module: 'game_formats' },
                { label: t('opponents'), href: '/opponents', icon: 'flag', prefix: '/opponents', module: 'opponents' },
                { label: t('venues'), href: '/venues', icon: 'location', prefix: '/venues', module: 'venues' },
                { label: t('activity_types'), href: '/activity-types', icon: 'heart', prefix: '/activity-types', module: 'activity_types' },
                { label: t('suppliers'), href: '/suppliers', icon: 'transactions', prefix: '/suppliers', module: 'suppliers' },
                { label: t('institutions'), href: '/institutions', icon: 'home', prefix: '/institutions', module: 'institutions' },
            ] },
            { key: 'system', label: t('nav.system'), icon: 'settings', items: [
                { label: t('users'), href: '/users', icon: 'members', prefix: '/users', match: /^\/users(?!\/(\d+\/)?activity)/, badge: pendingApprovals, module: 'users' },
                { label: t('activity.title'), href: '/users/activity', icon: 'task', prefix: '/users/activity', match: /^\/users\/(\d+\/)?activity/, module: 'users' },
                { label: t('roles'), href: '/roles', icon: 'flag', prefix: '/roles', superadminOnly: true },
                { label: t('settings'), href: '/settings', icon: 'settings', prefix: '/settings', module: 'settings' },
                { label: t('backup'), href: '/backups', icon: 'archive', prefix: '/backups', superadminOnly: true, desktopOnly: true },
            ] },
        ];

        return visibleSections(raw, {
            can,
            isSuperadmin: isSuperadmin.value,
            isDesktop: page.props.isDesktop ?? false,
        });
    });

    return { sections, url };
}
