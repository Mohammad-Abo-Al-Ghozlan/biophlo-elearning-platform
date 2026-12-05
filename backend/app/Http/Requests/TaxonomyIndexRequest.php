<?php

namespace App\Http\Requests;

use App\Enums\TaxonomyType;
use App\Http\Resources\PaginatedResource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

final class TaxonomyIndexRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->query();
    }

    /** @return array<string, list<string|Enum>> */
    public function rules(): array
    {
        $rules = PaginatedResource::rules();
        if ($this->route('type') === null) {
            $rules['type'] = ['sometimes', 'required', Rule::enum(TaxonomyType::class)];
        }

        return $rules;
    }
}
