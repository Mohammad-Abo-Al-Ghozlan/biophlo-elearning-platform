<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CohortMembersRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'learner_ids' => ['required', 'array', 'list', 'min:1', 'max:100'],
            'learner_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ];
    }
}
