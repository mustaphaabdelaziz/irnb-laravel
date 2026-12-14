<?php

namespace App\Http\Requests\Equipment;

use App\Models\EquipmentCatalog;
use App\Support\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReceiveStockRequest extends FormRequest
{
    public const MAX_NUMBERED_UNITS = 200;

    /**
     * Owner decision D4: an equipment user without Finance → view still
     * receives stock, but the price is ignored (the form has no field for it)
     * and recording the expense is refused.
     */
    protected function prepareForValidation(): void
    {
        if (! $this->seesMoney()) {
            $this->merge(['unit_price' => null, 'finance_account_id' => null]);
        }
    }

    public function rules(): array
    {
        return [
            'catalog_id' => ['required', 'exists:equipment_catalogs,id'],
            // A serial catalog gets one numbered row per unit, so a typo must
            // not create thousands of rows; a plain lot is a single row.
            'quantity' => ['required', 'integer', 'min:1', 'max:'.($this->receivesNumberedUnits() ? self::MAX_NUMBERED_UNITS : 100000)],
            // Numbered "{designation} N" per unit when several are received.
            'designation' => ['nullable', 'string', 'max:240'],
            // An expense of 0 would be silently skipped: ask for the price instead.
            'unit_price' => $this->boolean('record_expense') && $this->seesMoney()
                ? ['required', 'numeric', 'gt:0']
                : ['nullable', 'numeric', 'min:0'],
            'purchase_date' => ['required', 'date'],
            'condition' => ['required', 'in:New,Good,Fair,Poor,Damaged'],
            'location' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            // received_via is a plain string column (SQLite enum check
            // constraints cannot be altered later), so the allowed values are
            // enforced here.
            // When no money is spent the reason must be chosen (the form starts empty).
            'received_via' => [
                Rule::requiredIf(fn () => ! $this->boolean('record_expense')),
                'nullable',
                'in:purchase,donation,opening_balance,adjustment',
            ],
            'record_expense' => ['boolean', Rule::prohibitedIf(fn () => $this->boolean('record_expense') && ! $this->seesMoney())],
            'finance_account_id' => [
                'nullable',
                'integer',
                Rule::exists('finance_accounts', 'id')->where('is_active', true),
            ],
            'branch_ids' => ['array'],
            'branch_ids.*' => ['exists:branches,id'],
        ];
    }

    public function messages(): array
    {
        return [
            'unit_price.required' => __('validation.equipment_expense_needs_price'),
            'unit_price.gt' => __('validation.equipment_expense_needs_price'),
            'received_via.required' => __('validation.equipment_source_required'),
        ];
    }

    private function seesMoney(): bool
    {
        return Money::canSee($this->user());
    }

    private function receivesNumberedUnits(): bool
    {
        $catalogId = $this->input('catalog_id');

        return is_numeric($catalogId)
            && (bool) EquipmentCatalog::whereKey((int) $catalogId)->value('requires_serial');
    }
}
