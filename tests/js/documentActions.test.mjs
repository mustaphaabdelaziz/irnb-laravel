import { test } from 'node:test';
import assert from 'node:assert/strict';
import { documentActions } from '../../resources/js/lib/documentActions.js';

const all = () => true;
const none = () => false;
const photo = (extra = {}) => ({ type: { is_active: true, is_photo: true }, document: null, state: 'received_scanned', ...extra });

test('a Photo settled by the profile picture can still be received or exempted', () => {
    const actions = documentActions(photo(), all);
    assert.equal(actions.receive, true);
    assert.equal(actions.exempt, true);
    assert.equal(actions.renew, false);
    assert.equal(actions.unreceive, false);
});

test('a received record offers renew, upload, unreceive and exempt', () => {
    const actions = documentActions(photo({ document: { state: 'received' } }), all);
    assert.deepEqual(actions, { receive: false, renew: true, upload: true, unreceive: true, exempt: true, unexempt: false });
});

test('an exempt record only offers to undo the exemption', () => {
    const actions = documentActions(photo({ document: { state: 'exempt' } }), all);
    assert.deepEqual(actions, { receive: false, renew: false, upload: false, unreceive: false, exempt: false, unexempt: true });
});

test('an inactive type cannot be received nor exempted', () => {
    const actions = documentActions({ type: { is_active: false }, document: null }, all);
    assert.equal(actions.receive, false);
    assert.equal(actions.exempt, false);
});

test('each button follows its right', () => {
    const only = (wanted) => (module, action) => module === 'documents' && action === wanted;
    assert.equal(documentActions(photo(), only('add')).receive, true);
    assert.equal(documentActions(photo(), only('add')).exempt, false);
    assert.equal(documentActions(photo({ document: { state: 'received' } }), only('delete')).unreceive, true);
    assert.deepEqual(Object.values(documentActions(photo({ document: { state: 'received' } }), none)), [false, false, false, false, false, false]);
});
