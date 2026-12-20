import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    TAB_KEYS, DEFAULT_TAB, visibleTabs, resolveTab, tabFromUrl, urlWithTab, nextTabIndex, tabBadges, todoMessage, percent, tabScrollTop,
} from '../../resources/js/lib/playerTabs.js';

test('tabs keep the spec order and the overview is the default', () => {
    assert.deepEqual(TAB_KEYS, ['overview', 'money', 'attendance', 'documents', 'studies', 'equipment', 'profile']);
    assert.equal(DEFAULT_TAB, 'overview');
});

test('a viewer only sees the tabs their rights and the player allow', () => {
    assert.deepEqual(visibleTabs({}), ['overview', 'profile']);
    assert.deepEqual(visibleTabs({ money: true, attendance: true, documents: true, student: true, equipment: true }), TAB_KEYS);
    assert.deepEqual(visibleTabs({ games: true }), ['overview', 'attendance', 'profile']);
});

test('an unknown or hidden tab falls back to the overview', () => {
    const visible = ['overview', 'documents', 'profile'];
    assert.equal(resolveTab('documents', visible), 'documents');
    assert.equal(resolveTab('money', visible), 'overview');
    assert.equal(resolveTab('nope', visible), 'overview');
    assert.equal(resolveTab(null, visible), 'overview');
});

test('the tab is read from ?tab= and written back without losing other values', () => {
    assert.equal(tabFromUrl('/players/12?tab=money'), 'money');
    assert.equal(tabFromUrl('/players/12?attendance_branch=2&tab=attendance#card'), 'attendance');
    assert.equal(tabFromUrl('/players/12'), null);
    assert.equal(tabFromUrl(undefined), null);
    assert.equal(urlWithTab('/players/12', 'money'), '/players/12?tab=money');
    assert.equal(urlWithTab('/players/12?tab=money', 'overview'), '/players/12');
    assert.equal(urlWithTab('/players/12?attendance_branch=2', 'documents'), '/players/12?attendance_branch=2&tab=documents');
    assert.equal(urlWithTab('/players/12?tab=money#x', 'profile'), '/players/12?tab=profile#x');
});

test('arrow keys move along the bar and wrap; right-to-left flips the arrows', () => {
    assert.equal(nextTabIndex(0, 'ArrowRight', 4), 1);
    assert.equal(nextTabIndex(3, 'ArrowRight', 4), 0);
    assert.equal(nextTabIndex(0, 'ArrowLeft', 4), 3);
    assert.equal(nextTabIndex(0, 'ArrowLeft', 4, true), 1);
    assert.equal(nextTabIndex(2, 'Home', 4), 0);
    assert.equal(nextTabIndex(1, 'End', 4), 3);
    assert.equal(nextTabIndex(1, 'Enter', 4), null);
    assert.equal(nextTabIndex(0, 'ArrowRight', 0), null);
});

test('badges show only what calls for a look', () => {
    assert.deepEqual(tabBadges({}), {});
    assert.deepEqual(tabBadges({ money: 0, documents: 0, equipment: 0 }), {});
    assert.deepEqual(tabBadges({ money: 3000 }), { money: { value: 3000, kind: 'money', tone: 'red' } });
    assert.deepEqual(tabBadges({ attendance: { rate: 92.4, at_risk: false } }).attendance, { value: 92.4, kind: 'percent', tone: 'green' });
    assert.equal(tabBadges({ attendance: { rate: 40, at_risk: true } }).attendance.tone, 'amber');
    assert.equal(tabBadges({ attendance: { rate: null, at_risk: false } }).attendance, undefined);
    assert.deepEqual(tabBadges({ documents: 2, equipment: 1 }), {
        documents: { value: 2, kind: 'count', tone: 'amber' },
        equipment: { value: 1, kind: 'count', tone: 'slate' },
    });
});

test('each to-do line picks its message', () => {
    assert.deepEqual(todoMessage({ type: 'debt', amount: 10, name: 'Season', since: '2026-10-01' }), { key: 'player_page.todo.debt', params: { amount: 10, name: 'Season', since: '2026-10-01' } });
    assert.equal(todoMessage({ type: 'debt', amount: 10, name: null, since: null }).key, 'player_page.todo.debt_plain');
    assert.equal(todoMessage({ type: 'change', amount: 5 }).key, 'player_page.todo.change');
    assert.deepEqual(todoMessage({ type: 'documents', count: 2, names: ['A', 'B'] }), { key: 'player_page.todo.documents', params: { count: 2, names: ['A', 'B'] } });
    assert.equal(todoMessage({ type: 'equipment', count: 2, overdue: 0 }).key, 'player_page.todo.equipment');
    assert.equal(todoMessage({ type: 'equipment', count: 2, overdue: 1 }).key, 'player_page.todo.equipment_overdue');
    assert.equal(todoMessage({ type: 'attendance', rate: 40 }).key, 'player_page.todo.attendance');
    assert.equal(todoMessage({ type: 'attendance', rate: null }).key, 'player_page.todo.attendance_streak');
    assert.equal(todoMessage({ type: 'injury', since: '2026-12-01', body_part: null }).key, 'player_page.todo.injury');
    assert.equal(todoMessage({ type: 'injury', since: '2026-12-01', body_part: 'Knee' }).key, 'player_page.todo.injury_part');
    assert.equal(todoMessage({ type: 'other' }), null);
});

test('a rate reads as a whole percent', () => {
    assert.equal(percent(92.4), '92%');
    assert.equal(percent(0), '0%');
    assert.equal(percent(null), '—');
});

test('opening a tab from below the bar brings its start under the bar; above it nothing moves', () => {
    // Scrolled 900 px down, the bar's place is 500 px above the viewport, under an 85 px top bar.
    assert.equal(tabScrollTop(-500, 85, 900), 315);
    // The bar's place is still on screen below the top bar: stay.
    assert.equal(tabScrollTop(200, 85, 0), null);
    assert.equal(tabScrollTop(85, 85, 120), null);
    // Never above the page's top.
    assert.equal(tabScrollTop(-10, 85, 0), 0);
});
