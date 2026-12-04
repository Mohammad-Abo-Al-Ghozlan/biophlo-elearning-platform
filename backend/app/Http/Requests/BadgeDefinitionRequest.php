<?php

namespace App\Http\Requests;

use App\Models\BadgeDefinition;
use Illuminate\Foundation\Http\FormRequest;

final class BadgeDefinitionRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];

        return [
            'name' => [...$required, 'string', 'min:3', 'max:160', 'not_regex:/\x00/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000', 'not_regex:/\x00/'],
            'course_id' => [...$required, 'uuid'],
            'image_media_id' => [...$required, 'uuid'],
            'active' => ['sometimes', 'required', 'boolean'],
            'criteria' => [...$required, 'array:type,min_completion_percent,min_final_score_percent'],
            'criteria.type' => ['required_with:criteria', 'in:'.implode(',', BadgeDefinition::CRITERION_TYPES)],
            'criteria.min_completion_percent' => ['required_if:criteria.type,course_completion', 'prohibited_if:criteria.type,manual', 'nullable', 'integer', 'between:1,100'],
            'criteria.min_final_score_percent' => ['prohibited_if:criteria.type,manual', 'nullable', 'integer', 'between:0,100'],
            'id' => ['missing'],
            'retired_at' => ['missing'],
            'earned_count' => ['missing'],
        ];
    }
}
