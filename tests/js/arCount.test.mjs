import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createI18n } from 'vue-i18n';
import { arMembers, arPluralIndex } from '../../resources/js/lib/arCount.js';

const load = (l) => JSON.parse(readFileSync(new URL(`../../resources/js/i18n/${l}.json`, import.meta.url)));
const [ar, fr, en] = ['ar', 'fr', 'en'].map(load);

test('Arabic member counts agree with their number', () => {
    assert.equal(arMembers(1), 'عضو واحد');
    assert.equal(arMembers(2), 'عضوان');
    assert.equal(arMembers(3), '3 أعضاء');
    assert.equal(arMembers(7), '7 أعضاء');
    assert.equal(arMembers(10), '10 أعضاء');
    assert.equal(arMembers(11), '11 عضوًا');
    assert.equal(arMembers(25), '25 عضوًا');
    assert.equal(arMembers(103), '103 أعضاء');
    assert.equal(arMembers(112), '112 عضوًا');
    assert.equal(arMembers(100), '100 عضو');
    assert.equal(arMembers(102), '102 عضو');
});

test('Arabic plural rule picks one of four forms', () => {
    assert.deepEqual([0, 1, 2, 3, 10, 11, 25, 100].map((n) => arPluralIndex(n, 4)), [2, 0, 1, 2, 2, 3, 3, 3]);
    // From 100 on the last two digits decide.
    assert.deepEqual([103, 110, 111, 150, 205, 238].map((n) => arPluralIndex(n, 4)), [2, 2, 3, 3, 2, 3]);
    // 100, 101, 102, 200: a fifth form when the message has one.
    assert.deepEqual([100, 101, 102, 200, 103, 111].map((n) => arPluralIndex(n, 5)), [4, 4, 4, 4, 2, 3]);
    assert.equal(arPluralIndex(100, 4), 3);
});

test('Arabic plural rule copes with messages of fewer forms', () => {
    assert.equal(arPluralIndex(1, 2), 0);
    assert.equal(arPluralIndex(5, 2), 1);
    assert.equal(arPluralIndex(5, 1), 0);
});

test('player-count flashes agree with their number in ar/fr/en', () => {
    const say = (locale, n) => {
        const i18n = createI18n({ legacy: false, locale, messages: { ar, fr, en }, pluralRules: { ar: arPluralIndex } });
        return i18n.global.t('flash.players_assigned', { count: n }, n);
    };
    assert.equal(say('ar', 1), 'تم إسناد لاعب واحد.');
    assert.equal(say('ar', 2), 'تم إسناد لاعبَين.');
    assert.equal(say('ar', 7), 'تم إسناد 7 لاعبين.');
    assert.equal(say('ar', 12), 'تم إسناد 12 لاعبًا.');
    assert.equal(say('ar', 101), 'تم إسناد 101 لاعب.');
    assert.equal(say('ar', 238), 'تم إسناد 238 لاعبًا.');
    assert.equal(say('fr', 1), '1 joueur affecté.');
    assert.equal(say('fr', 3), '3 joueurs affectés.');
    assert.equal(say('en', 1), '1 player assigned.');
    assert.equal(say('en', 3), '3 players assigned.');
});

test('a linked coach name counts its sessions with the number agreement', () => {
    const say = (locale, n) => {
        const i18n = createI18n({ legacy: false, locale, messages: { ar, fr, en }, pluralRules: { ar: arPluralIndex } });
        return i18n.global.t('coach.legacy.linked_to', { name: 'وليد', count: n }, n);
    };
    assert.equal(say('ar', 1), 'مربوط بـ وليد (حصة واحدة)');
    assert.equal(say('ar', 2), 'مربوط بـ وليد (حصتان)');
    assert.equal(say('ar', 7), 'مربوط بـ وليد (7 حصص)');
    assert.equal(say('ar', 12), 'مربوط بـ وليد (12 حصةً)');
    assert.equal(say('ar', 100), 'مربوط بـ وليد (100 حصة)');
    assert.equal(say('fr', 1), 'Relié à وليد (1 séance)');
    assert.equal(say('fr', 3), 'Relié à وليد (3 séances)');
    assert.equal(say('en', 1), 'Linked to وليد (1 session)');
    assert.equal(say('en', 3), 'Linked to وليد (3 sessions)');
});
