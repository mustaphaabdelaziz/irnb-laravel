/**
 * Every stored status code the screens render, per domain, mapped to its i18n
 * key. The database keeps stable codes; only the label is translated.
 *
 * Codes match case-insensitively: transactions store "Paid", subscription
 * lines expose "paid" — both are the same code. Pure data + functions (no Vue)
 * so scripts/i18n-check.mjs can verify every key resolves in ar/fr/en.
 */
export const STATUS_KEYS = {
    payment: { paid: 'paid', partial: 'partial', unpaid: 'unpaid', exempt: 'exempt' },
    payment_order: { draft: 'po.status.draft', approved: 'po.status.approved', paid: 'po.status.paid', cancelled: 'po.status.cancelled' },
    purchase_order: { draft: 'pur.status.draft', sent: 'pur.status.sent', received: 'pur.status.received', cancelled: 'pur.status.cancelled' },
    // change_owed: a payment made with change the club owed the player (never offered in a form).
    payment_method: { cash: 'cash', bank: 'bank_transfer', ccp: 'ccp', baridimob: 'baridimob', cheque: 'cheque', other: 'other', change_owed: 'change_owed' },
    equipment: {
        available: 'available',
        rented: 'rented',
        'under repair': 'under_repair',
        'out of service': 'out_of_service',
        lost: 'lost',
        retired: 'retired',
    },
    meeting: { scheduled: 'scheduled', held: 'held', cancelled: 'cancelled' },
    rental_type: { rental: 'equipment.rental', assignment: 'equipment.assignment' },
};

const isEmpty = (code) => code === null || code === undefined || code === '';

/** The i18n key for a stored code, or null when the code is unknown. */
export function statusKey(domain, code) {
    if (isEmpty(code)) return null;
    return STATUS_KEYS[domain]?.[String(code).toLowerCase()] ?? null;
}

/** Translated label; '—' when empty, the raw code when unmapped (never blank). */
export function statusLabel(t, domain, code) {
    if (isEmpty(code)) return '—';
    const key = statusKey(domain, code);
    return key ? t(key) : String(code);
}

/**
 * The payment methods a form offers (the transaction form's list, which the
 * server accepts), plus a stored value outside it (old import, free text) so
 * an existing transaction never shows a blank method.
 */
export function paymentMethodOptions(current = null) {
    const codes = Object.keys(STATUS_KEYS.payment_method).filter((code) => code !== 'change_owed');
    return isEmpty(current) || codes.includes(current) ? codes : [...codes, current];
}

/** Badge colour of a payment status, the same on every screen. */
export function paymentStatusColor(code) {
    const key = String(code ?? '').toLowerCase();
    if (key === 'paid') return 'emerald';
    if (key === 'partial') return 'amber';
    if (key === 'exempt') return 'slate';
    return 'rose';
}
