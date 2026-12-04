<?php

namespace App\Http\Controllers;

use App\Contracts\ManualBadgeAwarder;
use App\Http\Requests\ManualBadgeAwardRequest;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;

final class ManualBadgeAwardController
{
    public function __invoke(ManualBadgeAwardRequest $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof Authenticatable, 401);
        abort_unless(app()->bound(ManualBadgeAwarder::class), 503, 'Manual badge awards are unavailable.');
        $fields = $request->validated();
        $badgeId = strtolower($fields['badge_id']);
        $learnerId = strtolower($fields['learner_id']);
        $awardId = app(ManualBadgeAwarder::class)->award(
            $actor, $badgeId, $learnerId, $fields['reason'], strtolower($fields['client_request_id']),
        );

        return response()->json(['data' => ['id' => $awardId, 'badge_id' => $badgeId, 'learner_id' => $learnerId]]);
    }
}
