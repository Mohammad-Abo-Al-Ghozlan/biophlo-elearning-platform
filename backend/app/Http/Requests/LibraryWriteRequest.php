<?php

namespace App\Http\Requests;

use App\Enums\LibraryKind;
use Illuminate\Foundation\Http\FormRequest;

final class LibraryWriteRequest extends FormRequest
{
    private const TEXT = 'regex:/\A[^\x00<>]+\z/u';

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];
        $library = $this->route('library');
        $rules = [
            'slug' => [...$required, 'string', 'max:64', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'title' => [...$required, 'string', 'max:160', self::TEXT],
            'summary' => ['sometimes', 'nullable', 'string', 'max:500', self::TEXT],
            'visibility' => ['sometimes', 'required', 'in:public,unlisted,private'],
            'status' => ['missing'],
            'published_at' => ['missing'],
            'id' => ['missing'],
        ];
        foreach (array_keys($library->taxonomies()) as $field) {
            $rules[$field] = ['sometimes', 'nullable', 'uuid'];
        }
        foreach ($library->files() as [$id, $label]) {
            $rules[$id] = ['sometimes', 'nullable', 'uuid'];
            $rules[$label] = ['sometimes', 'nullable', 'string', 'max:160', 'regex:/\A[^<>\x00-\x1F\x7F]+\z/u'];
        }

        return $rules + ($library === LibraryKind::Resource ? [
            'type' => ['sometimes', 'required', 'in:'.implode(',', LibraryKind::RESOURCE_TYPES)],
            'body' => ['sometimes', 'nullable', 'string', 'max:30000', self::TEXT],
            'author' => ['sometimes', 'nullable', 'string', 'max:120', self::TEXT],
            'license' => ['sometimes', 'nullable', 'string', 'max:120', self::TEXT],
            'course_id' => ['sometimes', 'nullable', 'uuid'],
        ] : [
            'year' => ['sometimes', 'nullable', 'integer', 'between:1900,2100'],
            'marks' => ['sometimes', 'nullable', 'integer', 'between:1,1000'],
            'session' => ['sometimes', 'nullable', 'string', 'max:40', self::TEXT],
            'paper_code' => ['sometimes', 'nullable', 'string', 'max:40', self::TEXT],
        ]);
    }
}
