// The player page's tabs (spec docs/superpowers/specs/2026-12-20-player-page-workspace-design.md §2–§4).
// Pure functions only: the page and its parts import them, node tests cover them.

export const TAB_KEYS = ['overview', 'money', 'attendance', 'documents', 'studies', 'equipment', 'profile'];
export const DEFAULT_TAB = 'overview';

/** The tabs this viewer sees, in bar order. */
export function visibleTabs({ money = false, attendance = false, games = false, documents = false, student = false, equipment = false } = {}) {
    const shown = { overview: true, money, attendance: attendance || games, documents, studies: student, equipment, profile: true };

    return TAB_KEYS.filter((key) => shown[key]);
}

/** The tab to open: the requested one when this viewer sees it, else the overview. */
export function resolveTab(requested, visible) {
    return typeof requested === 'string' && visible.includes(requested) ? requested : DEFAULT_TAB;
}

/** ?tab= of a URL (path and query, or absolute), or null. */
export function tabFromUrl(url) {
    if (typeof url !== 'string') return null;
    const query = url.split('#')[0].split('?')[1] ?? '';

    return new URLSearchParams(query).get('tab') || null;
}

/** The same URL opened on another tab; the overview drops ?tab=. Other query values and the hash stay. */
export function urlWithTab(url, tab) {
    const [beforeHash, ...hashParts] = url.split('#');
    const [path, query = ''] = beforeHash.split('?');
    const params = new URLSearchParams(query);
    if (tab === DEFAULT_TAB) params.delete('tab');
    else params.set('tab', tab);
    const search = params.toString();

    return `${path}${search ? `?${search}` : ''}${hashParts.length ? `#${hashParts.join('#')}` : ''}`;
}

/** WAI-ARIA tabs keyboard: the index to focus after `key`, or null to let the key through. In RTL the arrows flip. */
export function nextTabIndex(current, key, count, rtl = false) {
    if (count <= 0) return null;
    const forward = rtl ? 'ArrowLeft' : 'ArrowRight';
    const back = rtl ? 'ArrowRight' : 'ArrowLeft';
    if (key === forward) return (current + 1) % count;
    if (key === back) return (current - 1 + count) % count;
    if (key === 'Home') return 0;
    if (key === 'End') return count - 1;

    return null;
}

/** The tab badges worth a look (spec §2 table); the page formats `value` by `kind`. */
export function tabBadges(badges = {}) {
    const out = {};
    if (badges.money > 0) out.money = { value: badges.money, kind: 'money', tone: 'red' };
    if (badges.attendance && badges.attendance.rate !== null && badges.attendance.rate !== undefined) {
        out.attendance = { value: badges.attendance.rate, kind: 'percent', tone: badges.attendance.at_risk ? 'amber' : 'green' };
    }
    if (badges.documents > 0) out.documents = { value: badges.documents, kind: 'count', tone: 'amber' };
    if (badges.equipment > 0) out.equipment = { value: badges.equipment, kind: 'count', tone: 'slate' };

    return out;
}

/** The i18n key and raw parameters of one «يحتاج انتباهك» line; the page formats amounts, dates and lists. */
export function todoMessage(item) {
    switch (item.type) {
        case 'debt':
            return item.name && item.since
                ? { key: 'player_page.todo.debt', params: { amount: item.amount, name: item.name, since: item.since } }
                : { key: 'player_page.todo.debt_plain', params: { amount: item.amount } };
        case 'change':
            return { key: 'player_page.todo.change', params: { amount: item.amount } };
        case 'documents':
            return { key: 'player_page.todo.documents', params: { count: item.count, names: item.names } };
        case 'equipment':
            return item.overdue > 0
                ? { key: 'player_page.todo.equipment_overdue', params: { count: item.count, overdue: item.overdue } }
                : { key: 'player_page.todo.equipment', params: { count: item.count } };
        case 'attendance':
            return item.rate === null || item.rate === undefined
                ? { key: 'player_page.todo.attendance_streak', params: {} }
                : { key: 'player_page.todo.attendance', params: { rate: item.rate } };
        case 'injury':
            return item.body_part
                ? { key: 'player_page.todo.injury_part', params: { since: item.since, part: item.body_part } }
                : { key: 'player_page.todo.injury', params: { since: item.since } };
        default:
            return null;
    }
}

/** A rate (0–100) as a whole percent, or a dash. */
export function percent(rate) {
    return rate === null || rate === undefined ? '—' : `${Math.round(rate)}%`;
}

/**
 * Where the window scrolls when a tab opens (owner 2026-12-20): a reader below
 * the tab bar's place in the page is brought back so the new tab starts right
 * under the bar; one above it stays put (null).
 * anchorTop: the tab bar's place relative to the viewport; barTop: the height
 * stuck above it (the app's top bar); scrollY: the window's scroll.
 */
export function tabScrollTop(anchorTop, barTop, scrollY) {
    return anchorTop < barTop ? Math.max(0, scrollY + anchorTop - barTop) : null;
}
