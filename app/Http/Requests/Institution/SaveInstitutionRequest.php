<?php

namespace App\Http\Requests\Institution;

use App\Models\Institution;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * One institution, from the App Configuration page or the academic form's
 * quick add. A same name + city is allowed (the form only warns).
 */
class SaveInstitutionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by the route-name `permission` middleware
    }

    protected function prepareForValidation(): void
    {
        $trim = fn (string $key) => $this->filled($key) ? trim((string) $this->input($key)) : null;

        $this->merge([
            'name' => trim((string) $this->input('name')),
            'city' => $trim('city'),
            'address' => $trim('address'),
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', Rule::in(Institution::TYPES)],
            // Only the 58 coded wilayas (stray legacy rows have no code).
            'wilaya_id' => ['nullable', 'integer', Rule::exists('country_states', 'id')->whereNotNull('code')],
            'city' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
        ];
    }
}
