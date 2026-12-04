<?php

namespace App\Http\Controllers;

use App\Enums\PrerequisiteOverrideDecision;
use App\Http\Requests\CoursePrerequisitesWriteRequest;
use App\Http\Requests\PrerequisiteOverrideWriteRequest;
use App\Models\User;
use App\Services\CoursePrerequisiteGraph;
use App\Services\CoursePrerequisiteOverrides;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

final class CoursePrerequisiteController
{
    public const MANAGE = 'manage-course-prerequisites';

    public const OVERRIDE = 'manage-course-prerequisite-overrides';

    public function __construct(
        private readonly CoursePrerequisiteGraph $graph,
        private readonly CoursePrerequisiteOverrides $overrides,
    ) {}

    public function show(string $courseId): JsonResponse
    {
        return response()->json(['data' => $this->graph->snapshot($courseId)->toArray()]);
    }

    public function replace(CoursePrerequisitesWriteRequest $request, string $courseId): JsonResponse
    {
        $fields = $request->validated();
        $set = $this->graph->replace($courseId, (int) $fields['expected_version'], $fields['prerequisite_course_ids']);

        return response()->json(['data' => $set->toArray()]);
    }

    public function history(Request $request, string $courseId, string $learnerId): JsonResponse
    {
        $paging = Validator::make($request->query(), [
            'page' => ['sometimes', 'required', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ])->validate();

        return response()->json($this->overrides->history($courseId, $learnerId, (int) ($paging['page'] ?? 1), (int) ($paging['per_page'] ?? 50)));
    }

    public function recordOverride(PrerequisiteOverrideWriteRequest $request, string $courseId, string $learnerId): JsonResponse
    {
        $actor = $request->user('web');
        abort_unless($actor instanceof User, 401, 'Unauthenticated.');
        $fields = $request->validated();
        $event = $this->overrides->record(
            $actor,
            $courseId,
            $learnerId,
            (int) $fields['expected_version'],
            PrerequisiteOverrideDecision::from($fields['decision']),
            $fields['reason'],
        );

        return response()->json(['data' => $event], 201);
    }
}
