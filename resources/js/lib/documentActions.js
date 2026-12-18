// Which buttons one checklist item offers. `can(module, action)` is useCan().can.
// A profile picture settles the Photo, but its paper copies can still be
// recorded, so the Photo gets the same buttons as any document (owner, 2026-12-18).
export function documentActions(item, can) {
    const state = item.document?.state ?? null;
    const active = Boolean(item.type?.is_active);

    return {
        receive: !item.document && active && can('documents', 'add'),
        renew: state === 'received' && can('documents', 'edit'),
        upload: state === 'received' && can('documents', 'add'),
        // Recorded by mistake: back to missing. Gated as delete, since its files go too.
        unreceive: state === 'received' && can('documents', 'delete'),
        exempt: active && state !== 'exempt' && can('documents', 'edit'),
        unexempt: state === 'exempt' && can('documents', 'edit'),
    };
}
