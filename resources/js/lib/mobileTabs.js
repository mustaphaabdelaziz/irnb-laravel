// The phone tab bar's four destinations (the fifth tab, Menu, opens the drawer).
// Pure — no Vue, no `@/` imports — so `node --test` loads it directly.
// Items are looked up in the already permission-filtered sidebar sections, so a
// page the role cannot open never gets a tab.
import { isActive } from './navigation.js';

export const TAB_HREFS = ['/dashboard', '/players', '/attendance', '/transactions'];

export function mobileTabs(sections, url) {
    const items = sections.flatMap((section) => section.items);
    return TAB_HREFS
        .map((href) => items.find((item) => item.href === href))
        .filter(Boolean)
        .map((item) => ({ href: item.href, label: item.label, icon: item.icon, active: isActive(item, url) }));
}
