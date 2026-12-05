<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

final class MediaMetadataResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $file = $this->resource;

        return [
            'id' => $file->id,
            'filename' => $file->filename,
            'kind' => str_starts_with($file->mime_type, 'image/') ? 'image' : 'document',
            'mime_type' => $file->mime_type,
            'purpose' => $file->purpose,
            'visibility' => $file->visibility,
            'size_bytes' => (int) $file->size_bytes,
            'status' => $file->archived_at === null ? $file->status : 'archived',
            'alt_text' => $file->alt_text,
            'tags' => json_decode($file->tags, true, flags: JSON_THROW_ON_ERROR),
            'reference_count' => (int) $file->reference_count,
            'created_at' => Carbon::parse($file->created_at)->toISOString(),
            'archived_at' => $file->archived_at === null ? null : Carbon::parse($file->archived_at)->toISOString(),
        ];
    }
}
