import { test } from 'node:test';
import assert from 'node:assert/strict';
import { foldText, matchesWords, nameKey, searchWords, similarName } from '../../resources/js/lib/nameKey.js';

test('case, spaces, accents and punctuation do not count', () => {
    assert.equal(nameKey('  Ballon  de-Match '), 'ballondematch');
    assert.equal(nameKey('Ingénieur'), nameKey('INGENIEUR'));
    assert.equal(nameKey('Match  Ball'), nameKey('match ball'));
});

test('Arabic alef, taa and harakat forms count as one spelling', () => {
    assert.equal(nameKey('كرة مباراة'), nameKey('كره مباراه'));
    assert.equal(nameKey('أقمصة'), nameKey('اقمصه'));
    assert.equal(nameKey('كُرَة'), nameKey('كرة'));
    assert.equal(nameKey('كـرة'), nameKey('كرة'));
});

test('similarName finds the existing spelling, or null', () => {
    const names = ['Match Ball', 'كرة مباراة'];
    assert.equal(similarName(names, 'match  ball'), 'Match Ball');
    assert.equal(similarName(names, 'Match Ball'), 'Match Ball');
    assert.equal(similarName(names, 'كره مباراه'), 'كرة مباراة');
    assert.equal(similarName(names, 'Training Ball'), null);
    assert.equal(similarName(names, '   '), null);
    assert.equal(similarName(undefined, 'x'), null);
    // Part of a longer name, or holding a shorter one, from 4 letters on.
    assert.equal(similarName(names, 'Ball'), 'Match Ball');
    assert.equal(similarName(names, 'Match Ball Pro'), 'Match Ball');
    assert.equal(similarName(['كرة'], 'كرة قدم'), null, 'too short to count as part');
});

test('foldText keeps words, folds hamza, taa, yaa and harakat', () => {
    assert.equal(foldText('  إبراهيم   بن  داود '), 'ابراهيم بن داود');
    assert.equal(foldText('أنيس'), foldText('انيس'));
    assert.equal(foldText('حَمْزَة موسى'), 'حمزه موسي');
    assert.equal(foldText('FO-2026-00036'), 'fo-2026-00036');
});

test('searchWords drops the بن / بنت connectors and nickname brackets', () => {
    assert.deepEqual(searchWords('حني إبراهيم (بكير) بن داود'), ['حني', 'ابراهيم', 'بكير', 'داود']);
    assert.deepEqual(searchWords('   '), []);
});

test('matchesWords finds every word, hamza or not, in any order', () => {
    assert.ok(matchesWords(searchWords('ابراهيم حني'), 'حني إبراهيم', 'FO-1'));
    assert.ok(matchesWords(searchWords('أنيس'), 'انيس بكير'));
    assert.ok(matchesWords(searchWords('fo-1'), 'حني', 'FO-1'));
    assert.ok(!matchesWords(searchWords('ابراهيم سامي'), 'حني إبراهيم'));
    assert.ok(matchesWords([], 'anything'));
    assert.ok(matchesWords(searchWords('x'), null, undefined, 'x'));
});
