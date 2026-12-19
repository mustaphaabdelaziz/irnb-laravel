<?php

namespace App\Http\Requests\Player;

use App\Enums\EducationLevel;
use App\Models\PlayerAcademicYear;
use App\Support\UiLang;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * School info of one year, and the year itself (owner, 2026-12-18). Its
 * trimesters hang off the row, so they follow a new number. Omitted = kept.
 * The institution is picked from the list; the old typed name stays as it
 * was (read-only fallback) and is no longer written.
 */
class UpdateAcademicYearRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by the route-name `permission` middleware
    }

    public function rules(): array
    {
        return [
            'academic_year' => ['sometimes', 'required', 'integer', 'min:1990', 'max:2100'],
            'education_level' => ['required', Rule::in(EducationLevel::values())],
            'institution_id' => ['nullable', 'integer', Rule::exists('institutions', 'id')],
            'field_of_study' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $player = $this->route('player');
            /** @var PlayerAcademicYear $year */
            $year = $this->route('academicYear');

            if (! $player->is_student) {
                $validator->errors()->add('student', UiLang::get('academic_not_student'));
            }

            // A new level may shrink the scale (/20 → /10 for primary): refuse
            // it while a grade of the year would no longer fit.
            $level = EducationLevel::tryFrom((string) $this->input('education_level'));

            if ($level && $year->records()->where('gpa', '>', $level->scale())->exists()) {
                $validator->errors()->add('education_level', UiLang::get('academic_level_scale_conflict'));
            }

            // One row per player and year (unique key): say so instead of failing.
            if ($this->has('academic_year') && ! $validator->errors()->has('academic_year')
                && $player->academicYears()
                    ->where('academic_year', (int) $this->input('academic_year'))
                    ->whereKeyNot($year->id)
                    ->exists()) {
                $n = (int) $this->input('academic_year');
                $validator->errors()->add('academic_year', str_replace('{year}', $n.'/'.($n + 1), UiLang::get('academic_year_taken')));
            }
        });
    }
}
