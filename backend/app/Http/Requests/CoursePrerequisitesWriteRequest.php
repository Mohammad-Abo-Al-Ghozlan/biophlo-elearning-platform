<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CoursePrerequisitesWriteRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:0'],
            'prerequisite_course_ids' => ['present', 'array', 'list', 'max:50'],
            'prerequisite_course_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ];
    }
}
