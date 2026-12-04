<?php

namespace App\Http\Resources;

use App\Models\BadgeDefinition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BadgeDefinition */
final class BadgeDefinitionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'course_id' => $this->course_id,
            'image_media_id' => $this->image_media_id,
            'active' => $this->active,
            'retired_at' => $this->retired_at?->toISOString(),
            'criteria' => [
                'type' => $this->criterion_type,
                'min_completion_percent' => $this->min_completion_percent,
                'min_final_score_percent' => $this->min_final_score_percent,
            ],
        ];
    }
}
