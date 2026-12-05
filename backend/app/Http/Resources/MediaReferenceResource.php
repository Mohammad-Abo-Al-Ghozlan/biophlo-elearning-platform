<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class MediaReferenceResource extends JsonResource
{
    /** @return array{type: string, target_id: string} */
    public function toArray(Request $request): array
    {
        $reference = $this->resource;

        return match (true) {
            $reference->badge_definition_id !== null => ['type' => 'badge_artwork', 'target_id' => $reference->badge_definition_id],
            $reference->course_id !== null => ['type' => 'course_cover', 'target_id' => $reference->course_id],
            $reference->course_version_id !== null => ['type' => 'course_version_cover', 'target_id' => $reference->course_version_id],
            $reference->resource_id !== null => ['type' => 'resource_file', 'target_id' => $reference->resource_id],
            $reference->question_paper_id !== null => ['type' => 'question_paper', 'target_id' => $reference->question_paper_id],
            default => ['type' => 'mark_scheme', 'target_id' => $reference->mark_scheme_paper_id],
        };
    }
}
