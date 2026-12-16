<?php

namespace App\Http\Requests\Handout;

use App\Models\Player;
use App\Models\PlayerStatus;
use App\Support\CategoryOwnership;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreHandoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', Rule::unique('handouts', 'name')->ignore($this->route('handout')?->id)],
            'details' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'pieces' => ['required', 'array', 'min:1', 'max:30'],
            'pieces.*.id' => ['nullable', 'integer'],
            'pieces.*.name' => ['required', 'string', 'max:100'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['integer', 'exists:categories,id'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['integer', 'exists:branches,id'],
            // Absent: the statuses stay as they are. Sent: at least one, never `left`.
            'status_ids' => ['sometimes', 'array', 'min:1'],
            'status_ids.*' => ['integer', 'exists:player_statuses,id', Rule::notIn(array_filter([Player::leftStatusId()]))],
        ];
    }

    public function messages(): array
    {
        return [
            'status_ids.min' => __('validation.handout_status_required'),
            'status_ids.*.not_in' => __('validation.handout_status_left'),
        ];
    }

    /** A category must belong to a ticked branch, if any. One already saved stays until edited. */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $stored = $this->route('handout')?->categories()->pluck('categories.id');
            if (CategoryOwnership::outside($this->input('category_ids'), (array) $this->input('branch_ids', []), $stored)) {
                $validator->errors()->add('category_ids', __('validation.category_other_branch'));
            }
        });
    }

    /** @return array{name: string, details: ?string, is_active: bool} */
    public function handoutAttributes(): array
    {
        return [
            'name' => trim((string) $this->validated('name')),
            'details' => $this->validated('details'),
            'is_active' => (bool) ($this->validated('is_active') ?? true),
        ];
    }

    /**
     * The statuses to sync, or null when the form sent none. Every status but
     * `left` ticked is stored as none, so a status added later is covered too.
     *
     * @return list<int>|null
     */
    public function statusSync(): ?array
    {
        if (! $this->has('status_ids')) {
            return null;
        }

        $ticked = collect($this->validated('status_ids'))->map(fn ($id) => (int) $id)->unique()->sort()->values();
        $all = PlayerStatus::query()->whereKeyNot(Player::leftStatusId() ?? 0)->orderBy('id')->pluck('id');

        return $ticked->all() === $all->all() ? [] : $ticked->all();
    }

    /** @return list<array{id: ?int, name: string}> in the order sent */
    public function pieces(): array
    {
        return collect($this->validated('pieces'))
            ->map(fn (array $piece) => ['id' => isset($piece['id']) ? (int) $piece['id'] : null, 'name' => trim($piece['name'])])
            ->values()
            ->all();
    }
}
