<?php

namespace App\Http\Requests;

use App\Models\Announcement;
use Illuminate\Foundation\Http\FormRequest;

final class AnnouncementWriteRequest extends FormRequest
{
    public const INSTANT = 'regex:/\A\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/';

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $create = $this->isMethod('POST');
        $required = $create ? ['required'] : ['sometimes', 'required'];
        $text = ['string', 'regex:/\A[^\x00]*\z/u'];

        return [
            'title' => [...$required, ...$text, 'max:160'],
            'excerpt' => ['sometimes', 'nullable', ...$text, 'max:500'],
            'body' => [...$required, ...$text, 'max:20000'],
            'category' => [...$required, 'in:'.implode(',', Announcement::CATEGORIES)],
            'is_important' => ['sometimes', 'required', 'boolean'],
            'audience_type' => [...$required, 'in:course,cohort'],
            'course_id' => ['required_if:audience_type,course', 'prohibited_unless:audience_type,course', 'nullable', 'uuid'],
            'cohort_ids' => ['required_if:audience_type,cohort', 'prohibited_unless:audience_type,cohort', 'nullable', 'array', 'list', 'min:1', 'max:100'],
            'cohort_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
            'expires_at' => ['sometimes', 'nullable', 'string', 'date', self::INSTANT],
            'version' => $create ? ['missing'] : ['required', 'integer', 'min:1'],
            'id' => ['missing'],
            'author_id' => ['missing'],
            'status' => ['missing'],
            'scheduled_by' => ['missing'],
            'publish_at' => ['missing'],
            'published_at' => ['missing'],
        ];
    }
}
