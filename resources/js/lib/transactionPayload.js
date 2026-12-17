// What TransactionForm posts. Correct mode (cancel + corrected copy) also carries
// the cancel reason and with_copy; create/edit never leak a `reason` key.
export function transactionPayload(data, { isEdit = false, isCorrect = false } = {}) {
    const { reason, ...rest } = data;
    return {
        ...rest,
        related_entity_id: data.related_entity_id || null,
        supplier_id: data.supplier_id || null,
        board_meeting_id: data.board_meeting_id || null,
        related_entity_type: data.related_entity_id ? 'Player' : null,
        ...(isEdit && !isCorrect ? { _method: 'put' } : {}),
        ...(isCorrect ? { reason: reason ?? '', with_copy: true } : {}),
    };
}
