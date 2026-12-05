<?php

namespace App\Http\Resources;

use App\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Announcement */
final class AnnouncementResource extends JsonResource
{
    /** @return array<string|int, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'excerpt' => $this->excerpt,
            'body' => $this->body,
            'category' => $this->category,
            'author' => $this->author?->name,
            'is_important' => $this->is_important,
            'published_at' => $this->published_at?->toISOString(),
            'read_at' => $this->whenHas('read_at', fn () => $this->read_at?->toISOString()),
            $this->mergeWhen($this->relationLoaded('cohorts'), fn () => [
                'audience_type' => $this->audience_type,
                'course_id' => $this->course_id,
                'cohort_ids' => $this->cohorts->pluck('id')->all(),
                'status' => $this->status,
                'version' => $this->version,
                'publish_at' => $this->publish_at?->toISOString(),
                'expires_at' => $this->expires_at?->toISOString(),
            ]),
        ];
    }
}
