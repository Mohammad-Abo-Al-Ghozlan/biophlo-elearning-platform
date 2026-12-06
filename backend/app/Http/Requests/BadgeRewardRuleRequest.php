<?php

namespace App\Http\Requests;

use App\Models\BadgeRewardRule;
use Illuminate\Foundation\Http\FormRequest;

final class BadgeRewardRuleRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $required = $this->isMethod('POST') ? ['required'] : ['sometimes', 'required'];

        return [
            'name' => [...$required, 'string', 'min:3', 'max:160', 'not_regex:/\x00/'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000', 'not_regex:/\x00/'],
            'required_badges' => [...$required, 'integer', 'between:1,2147483647'],
            'reward_kind' => [...$required, 'in:'.BadgeRewardRule::RESOURCE_REWARD.','.BadgeRewardRule::COURSE_REWARD],
            'target_id' => [...$required, 'uuid'],
            'active' => ['sometimes', 'required', 'boolean'],
            'repeatable' => ['sometimes', 'required', 'boolean'],
            'id' => ['missing'],
            'retired_at' => ['missing'],
            'redemption_count' => ['missing'],
        ];
    }
}
