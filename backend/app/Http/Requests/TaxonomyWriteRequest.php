<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class TaxonomyWriteRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];

        return [
            'name' => [...$required, 'string', 'max:120', 'not_regex:/[<>\x00-\x1F\x7F]/'],
            'slug' => [...$required, 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'sort_order' => ['sometimes', 'required', 'integer', 'between:0,999999'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'id' => ['missing'],
            'type' => ['missing'],
            'created_at' => ['missing'],
            'updated_at' => ['missing'],
        ];
    }
}
