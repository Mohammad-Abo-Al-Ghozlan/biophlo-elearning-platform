<?php

namespace App\Http\Requests;

use App\Models\Cohort;
use Illuminate\Foundation\Http\FormRequest;

final class CohortWriteRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];
        $instant = ['sometimes', 'nullable', 'string', 'date', 'regex:/\A\d{4}-\d{2}-\d{2}T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/'];

        return [
            'name' => [...$required, 'string', 'max:160', 'not_regex:/\x00/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000', 'not_regex:/\x00/'],
            'status' => ['sometimes', 'required', 'in:'.implode(',', Cohort::STATUSES)],
            'starts_at' => $instant,
            'ends_at' => $instant,
            'id' => ['missing'],
            'created_at' => ['missing'],
            'updated_at' => ['missing'],
        ];
    }
}
