<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class MediaMetadataRequest extends FormRequest
{
    public const TAG = 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'alt_text' => ['sometimes', 'nullable', 'string', 'max:240', 'regex:/\A[^<>\x00-\x1F\x7F]+\z/u'],
            'tags' => ['sometimes', 'array', 'list', 'max:20'],
            'tags.*' => ['required', 'string', 'distinct', 'max:40', self::TAG],
            'archived' => ['sometimes', 'required', 'boolean'],
            'id' => ['missing'],
            'owner_id' => ['missing'],
            'filename' => ['missing'],
            'mime_type' => ['missing'],
            'purpose' => ['missing'],
            'visibility' => ['missing'],
            'status' => ['missing'],
            'size_bytes' => ['missing'],
            'object_key' => ['missing'],
            'sha256' => ['missing'],
            'archived_at' => ['missing'],
            'deleted_at' => ['missing'],
        ];
    }
}
