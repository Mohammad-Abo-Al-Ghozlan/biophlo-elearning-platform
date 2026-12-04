<?php

namespace App\Http\Resources;

use App\Models\BadgeRewardRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BadgeRewardRule */
final class BadgeRewardRuleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'required_badges' => $this->required_badges,
            'reward_kind' => $this->reward_kind,
            'target_id' => $this->target_id,
            'active' => $this->active,
            'repeatable' => $this->repeatable,
            'retired_at' => $this->retired_at?->toISOString(),
        ];
    }
}
