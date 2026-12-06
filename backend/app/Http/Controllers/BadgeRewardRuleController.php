<?php

namespace App\Http\Controllers;

use App\Http\Requests\BadgeRewardRuleRequest;
use App\Http\Resources\BadgeRewardRuleResource;
use App\Http\Resources\PaginatedResource;
use App\Models\BadgeRewardRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class BadgeRewardRuleController
{
    public const ASSIGN_RESOURCE = 'assign-badge-reward-resource';

    public const ASSIGN_COURSE = 'assign-badge-reward-course';

    public function index(Request $request): JsonResponse
    {
        return PaginatedResource::response(BadgeRewardRule::query()->orderBy('name')->orderBy('id'), $request, BadgeRewardRuleResource::class);
    }

    public function store(BadgeRewardRuleRequest $request): JsonResponse
    {
        $rule = DB::transaction(fn (): BadgeRewardRule => $this->save(new BadgeRewardRule, $request->validated()));

        return (new BadgeRewardRuleResource($rule))->response()->setStatusCode(201);
    }

    public function show(string $id): BadgeRewardRuleResource
    {
        return new BadgeRewardRuleResource(BadgeRewardRule::query()->findOrFail($id));
    }

    public function update(BadgeRewardRuleRequest $request, string $id): BadgeRewardRuleResource
    {
        $rule = DB::transaction(function () use ($request, $id): BadgeRewardRule {
            $rule = BadgeRewardRule::query()->lockForUpdate()->findOrFail($id);
            abort_if($rule->retired_at !== null, 409, 'Retired reward rules are read-only.');

            return $this->save($rule, $request->validated());
        });

        return new BadgeRewardRuleResource($rule);
    }

    public function destroy(string $id): Response
    {
        DB::transaction(function () use ($id): void {
            $rule = BadgeRewardRule::query()->lockForUpdate()->findOrFail($id);
            if ($rule->retired_at === null) {
                $rule->active = false;
                $rule->retired_at = $rule->freshTimestamp();
                $rule->save();
            }
        });

        return response()->noContent();
    }

    /** @param array<string, mixed> $fields */
    private function save(BadgeRewardRule $rule, array $fields): BadgeRewardRule
    {
        if (isset($fields['target_id'])) {
            $fields['target_id'] = strtolower($fields['target_id']);
        }
        $rule->fill($fields);
        if ($rule->reward_kind === BadgeRewardRule::COURSE_REWARD && $rule->repeatable) {
            throw ValidationException::withMessages(['repeatable' => 'A course reward can only be redeemed once.']);
        }
        $permission = $rule->reward_kind === BadgeRewardRule::COURSE_REWARD ? self::ASSIGN_COURSE : self::ASSIGN_RESOURCE;
        if ((! $rule->exists || $rule->isDirty(['target_id', 'reward_kind']) || ($rule->active && $rule->isDirty('active')))
            && Gate::denies($permission, [$rule->target_id])) {
            throw ValidationException::withMessages(['target_id' => 'Select a published reward target.']);
        }
        $rule->save();

        return $rule->refresh();
    }
}
