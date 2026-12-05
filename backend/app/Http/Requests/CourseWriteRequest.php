<?php

namespace App\Http\Requests;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;

final class CourseWriteRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];
        $instant = ['sometimes', 'nullable', 'string', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/'];
        $text = ['string', 'not_regex:/\x00/'];
        $rules = [
            'title' => [...$required, ...$text, 'max:160'],
            'slug' => [...$required, 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'locale' => [...$required, 'string', 'max:35', 'regex:/\A[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*\z/'],
            'subtitle' => ['sometimes', 'nullable', ...$text, 'max:160'],
            'short_description' => ['sometimes', 'nullable', ...$text, 'max:500'],
            'description' => ['sometimes', 'nullable', ...$text, 'max:30000'],
            'instructor_id' => ['sometimes', 'nullable', 'uuid'],
            'cover_media_id' => ['sometimes', 'nullable', 'uuid'],
            'objectives' => ['sometimes', 'array', 'list', 'max:30'],
            'objectives.*' => ['required', ...$text, 'max:500'],
            'requirements' => ['sometimes', 'array', 'list', 'max:30'],
            'requirements.*' => ['required', ...$text, 'max:500'],
            'estimated_study_minutes' => ['sometimes', 'nullable', 'integer', 'between:1,2147483647'],
            'assessment_strategy' => ['sometimes', 'nullable', ...$text, 'max:5000'],
            'visibility' => ['sometimes', 'required', 'in:private,unlisted,public'],
            'enrollment_opens_at' => $instant,
            'enrollment_closes_at' => $instant,
            'seat_limit' => ['sometimes', 'nullable', 'integer', 'between:1,2147483647'],
            'meta_title' => ['sometimes', 'nullable', ...$text, 'max:60'],
            'meta_description' => ['sometimes', 'nullable', ...$text, 'max:160'],
            'canonical_url' => ['sometimes', 'nullable', 'string', 'url:http,https', 'max:2048'],
            'id' => ['missing'],
            'status' => ['missing'],
            'publish_at' => ['missing'],
            'published_at' => ['missing'],
            'created_at' => ['missing'],
            'updated_at' => ['missing'],
            'access_duration' => ['missing'],
        ];

        foreach (array_keys(Course::TAXONOMY_TYPES) as $field) {
            $rules[$field] = ['sometimes', 'nullable', 'uuid'];
        }

        return $rules;
    }
}
