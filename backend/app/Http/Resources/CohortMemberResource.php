<?php

namespace App\Http\Resources;

use App\Models\CohortMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CohortMember */
final class CohortMemberResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'cohort_id' => $this->cohort_id,
            'learner_id' => $this->learner_id,
            'joined_at' => $this->joined_at->toISOString(),
        ];
    }
}
