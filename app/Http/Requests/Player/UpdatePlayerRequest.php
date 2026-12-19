<?php

namespace App\Http\Requests\Player;

use App\Models\Player;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdatePlayerRequest extends FormRequest
{
    use ValidatesRegistrations;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'firstname' => ['required', 'string', 'max:255'],
            'lastname' => ['required', 'string', 'max:255'],
            'nickname' => ['nullable', 'string', 'max:255'],
            'father' => ['nullable', 'string', 'max:255'],
            'grandfather' => ['nullable', 'string', 'max:255'],
            // Family situation (owner 2026-12-18); null = not filled in.
            'father_status' => ['nullable', 'string', Rule::in(Player::PARENT_STATUSES)],
            'mother_status' => ['nullable', 'string', Rule::in(Player::PARENT_STATUSES)],
            'parents_status' => ['nullable', 'string', Rule::in(Player::PARENTS_STATUSES)],
            'birthdate' => ['nullable', 'date', 'before:today', 'after:1900-01-01'],
            'gender' => ['nullable', 'string', 'in:Male,Female'],
            'phones' => ['nullable', 'array'],
            'phones.*' => ['string', 'max:20'],
            'email' => ['nullable', 'email', 'max:255'],
            'status_class' => ['nullable', 'string', 'max:255'],
            'status_value' => ['nullable', 'string', 'max:255'],
            'status_id' => ['nullable', 'exists:player_statuses,id'],
            // Kept only while the status is "left" — Player clears it otherwise.
            'left_at' => ['nullable', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'state' => ['nullable', 'string', 'max:255'],
            // Only a coded (official) row may be chosen — a stray/duplicate
            // legacy row the wilaya-sync migration left uncoded is never a
            // valid choice, same as it's never offered in the form.
            'wilaya_id' => ['nullable', 'integer', Rule::exists('country_states', 'id')->whereNotNull('code')],
            'city' => ['nullable', 'string', 'max:255'],
            'is_student' => ['nullable', 'boolean'],
            'member_job_id' => ['nullable', 'integer', 'exists:member_jobs,id'],
            'join_year' => ['nullable', 'integer', 'min:1900', 'max:'.(date('Y') + 1)],
            'category_id' => ['nullable', 'integer', 'exists:categories,id'],
            'position_id' => ['nullable', 'integer', 'exists:positions,id'],
            'other_position_ids' => ['nullable', 'array'],
            'other_position_ids.*' => ['integer', 'exists:positions,id'],
            ...$this->registrationRules(),
            'team' => ['nullable', 'string', 'max:255'],
            'health_medical_conditions' => ['nullable', 'string'],
            'health_blood_group_rhesus' => ['nullable', 'string', 'max:10'],
            'licence_number' => ['nullable', 'string', 'max:50'],
            'archived' => ['nullable', 'boolean'],
            'picture' => ['nullable', 'image', 'max:5120'],
            'emergency_contacts' => ['nullable', 'array'],
            'emergency_contacts.*.name' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.relationship' => ['nullable', 'string', 'max:255'],
            'emergency_contacts.*.phones' => ['nullable', 'array'],
            'emergency_contacts.*.phones.*' => ['string', 'max:20'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $main = $this->input('position_id');
            $others = (array) $this->input('other_position_ids', []);

            // The main position is already recorded; repeating it would show the
            // same abbreviation twice on the player's card.
            if ($main && in_array((int) $main, array_map('intval', $others), true)) {
                $validator->errors()->add('other_position_ids', __('The main position is already listed.'));
            }
        });

        $this->validateRegistrations($validator, $this->route('player'));
    }
}
