<?php

namespace App\Http\Requests;

use App\Enums\PrerequisiteOverrideDecision;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

final class PrerequisiteOverrideWriteRequest extends FormRequest
{
    /** @return array<string, list<string|Enum>> */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:0'],
            'decision' => ['required', 'string', Rule::enum(PrerequisiteOverrideDecision::class)],
            'reason' => ['required', 'string', 'between:10,500', 'not_regex:/[\x00-\x1F\x7F]/'],
            'actor_id' => ['missing'],
            'course_id' => ['missing'],
            'learner_id' => ['missing'],
        ];
    }
}
