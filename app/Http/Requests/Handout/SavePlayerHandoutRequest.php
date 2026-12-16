<?php

namespace App\Http\Requests\Handout;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** One player's row on a handout: ticked pieces + details. handed_by is set by the server. */
class SavePlayerHandoutRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $handoutId = $this->route('playerHandout')?->handout_id;

        return [
            'piece_ids' => ['nullable', 'array'],
            'piece_ids.*' => ['integer', Rule::exists('handout_pieces', 'id')->where('handout_id', $handoutId)],
            'taken_at' => ['nullable', 'date'],
            'size' => ['nullable', 'string', 'max:30'],
            'shirt_number' => ['nullable', 'string', 'max:10'],
            'note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
