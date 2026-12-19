import { test } from 'node:test';
import assert from 'node:assert/strict';
import { paymentStatusColor } from '../../resources/js/lib/statusLabels.js';

test('payment status colours are the same for any casing', () => {
    assert.equal(paymentStatusColor('paid'), 'emerald');
    assert.equal(paymentStatusColor('Paid'), 'emerald');
    assert.equal(paymentStatusColor('PARTIAL'), 'amber');
    assert.equal(paymentStatusColor('Exempt'), 'slate');
});

test('unpaid, unknown and empty statuses read as rose', () => {
    for (const code of ['unpaid', 'Unpaid', 'whatever', '', null, undefined]) {
        assert.equal(paymentStatusColor(code), 'rose');
    }
});

test('payment method options: the full form list, plus a stored value outside it', async () => {
    const { paymentMethodOptions } = await import('../../resources/js/lib/statusLabels.js');
    const all = ['cash', 'bank', 'ccp', 'baridimob', 'cheque', 'other'];
    assert.deepEqual(paymentMethodOptions(), all);
    assert.deepEqual(paymentMethodOptions('cheque'), all);
    assert.deepEqual(paymentMethodOptions('virement ancien'), [...all, 'virement ancien']);
    assert.deepEqual(paymentMethodOptions(''), all);
});

test('change owed is a payment method label but never offered in a form', async () => {
    const { paymentMethodOptions, STATUS_KEYS } = await import('../../resources/js/lib/statusLabels.js');
    assert.equal(STATUS_KEYS.payment_method.change_owed, 'change_owed');
    assert.ok(!paymentMethodOptions().includes('change_owed'));
    assert.deepEqual(paymentMethodOptions('change_owed').at(-1), 'change_owed');
});
