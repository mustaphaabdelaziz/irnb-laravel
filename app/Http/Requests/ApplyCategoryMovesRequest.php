<?php

namespace App\Http\Requests;

use App\Support\Season;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ApplyCategoryMovesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Players → edit is checked by the permission middleware.
    }

    public function rules(): array
    {
        $current = Season::current()->startYear;

        return [
            'season' => ['required', 'integer', Rule::in([$current, $current + 1])],
            'moves' => ['required', 'array', 'min:1', 'max:2000'],
            'moves.*.registration_id' => ['required', 'integer', 'distinct'],
            'moves.*.from_category_id' => ['required', 'integer'],
            'moves.*.category_id' => ['required', 'integer'],
        ];
    }
}
