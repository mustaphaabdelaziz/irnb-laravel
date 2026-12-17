<?php

namespace App\Http\Requests\Transaction;

/**
 * Cancel a transaction: a reason, and the full transaction form when a
 * corrected copy is entered in the same step.
 */
class CancelTransactionRequest extends StoreTransactionRequest
{
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
            'with_copy' => ['nullable', 'boolean'],
            ...($this->boolean('with_copy') ? parent::rules() : []),
        ];
    }
}
