import test from 'node:test';
import assert from 'node:assert/strict';
import { mobileTabs, TAB_HREFS } from '../../resources/js/lib/mobileTabs.js';

const item = (href, extra = {}) => ({ href, label: href.slice(1), icon: 'dot', prefix: href, ...extra });
const sections = [
    { key: 'dashboard', items: [item('/dashboard')] },
    { key: 'members', items: [item('/players'), item('/subscriptions'), item('/attendance')] },
    { key: 'finance', items: [item('/transactions'), item('/finance')] },
];

test('the four tabs come out in the fixed order', () => {
    assert.deepEqual(TAB_HREFS, ['/dashboard', '/players', '/attendance', '/transactions']);
    assert.deepEqual(mobileTabs(sections, '/dashboard').map((tab) => tab.href), TAB_HREFS);
});

test('a page the role cannot open is not in the sections, so its tab is dropped', () => {
    const noFinance = sections.filter((s) => s.key !== 'finance');
    assert.deepEqual(mobileTabs(noFinance, '/dashboard').map((tab) => tab.href), ['/dashboard', '/players', '/attendance']);
});

test('the current page tab is active, sub-pages included', () => {
    const tabs = mobileTabs(sections, '/players/12/edit');
    assert.equal(tabs.find((tab) => tab.href === '/players').active, true);
    assert.equal(tabs.filter((tab) => tab.active).length, 1);
});

test('a tab keeps label and icon from the menu item', () => {
    const [first] = mobileTabs([{ key: 'd', items: [item('/dashboard', { label: 'Tableau', icon: 'dashboard' })] }], '/');
    assert.deepEqual(first, { href: '/dashboard', label: 'Tableau', icon: 'dashboard', active: false });
});
