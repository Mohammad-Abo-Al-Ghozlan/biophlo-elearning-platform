<?php

namespace App\Http\Controllers;

use App\Http\Requests\CohortMembersRequest;
use App\Http\Requests\CohortWriteRequest;
use App\Http\Resources\CohortMemberResource;
use App\Http\Resources\CohortResource;
use App\Http\Resources\PaginatedResource;
use App\Models\Cohort;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CohortController
{
    public const ASSIGN_LEARNER = 'assign-cohort-learner';

    public function index(Request $request): JsonResponse
    {
        return PaginatedResource::response(Cohort::query()->orderBy('name')->orderBy('id'), $request, CohortResource::class);
    }

    public function store(CohortWriteRequest $request): JsonResponse
    {
        $cohort = $this->save(new Cohort, $request->validated());

        return (new CohortResource($cohort))->response()->setStatusCode(201);
    }

    public function show(string $id): CohortResource
    {
        return new CohortResource(Cohort::query()->findOrFail($id));
    }

    public function update(CohortWriteRequest $request, string $id): CohortResource
    {
        $cohort = DB::transaction(fn (): Cohort => $this->save(
            Cohort::query()->lockForUpdate()->findOrFail($id), $request->validated(),
        ));

        return new CohortResource($cohort);
    }

    public function destroy(string $id): JsonResponse|Response
    {
        try {
            $deleted = Cohort::query()->whereKey($id)->delete();
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() !== '23503') {
                throw $exception;
            }

            return response()->json(['message' => 'This cohort is still in use.'], 409);
        }
        abort_if($deleted === 0, 404);

        return response()->noContent();
    }

    public function members(Request $request, string $id): JsonResponse
    {
        return DB::transaction(function () use ($request, $id): JsonResponse {
            $cohort = Cohort::query()->sharedLock()->findOrFail($id);
            $members = $cohort->members()->getQuery()->orderBy('learner_id');

            return PaginatedResource::response($members, $request, CohortMemberResource::class);
        });
    }

    public function addMembers(CohortMembersRequest $request, string $id): JsonResponse
    {
        $learnerIds = array_map(strtolower(...), $request->validated('learner_ids'));
        $members = DB::transaction(function () use ($id, $learnerIds) {
            $cohort = $this->lockRoster($id);
            $errors = [];
            foreach ($learnerIds as $index => $learnerId) {
                if (Gate::denies(self::ASSIGN_LEARNER, [$learnerId, $cohort])) {
                    $errors["learner_ids.$index"] = 'Select an eligible learner for this cohort.';
                }
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $rows = array_map(fn (string $learnerId): array => [
                'id' => (string) Str::uuid7(),
                'cohort_id' => $cohort->id,
                'learner_id' => $learnerId,
            ], $learnerIds);
            $cohort->members()->insertOrIgnore($rows);

            return $cohort->members()->whereIn('learner_id', $learnerIds)->orderBy('learner_id')->get();
        });

        return response()->json(['data' => CohortMemberResource::collection($members)]);
    }

    public function removeMember(string $id, string $learnerId): Response
    {
        DB::transaction(function () use ($id, $learnerId): void {
            $cohort = $this->lockRoster($id);
            $deleted = $cohort->members()->where('learner_id', $learnerId)->delete();
            abort_if($deleted === 0, 404);
        });

        return response()->noContent();
    }

    private function lockRoster(string $id): Cohort
    {
        $cohort = Cohort::query()->lockForUpdate()->findOrFail($id);
        abort_if($cohort->status === 'archived', 409, 'Archived cohort rosters are read-only.');

        return $cohort;
    }

    /** @param array<string, mixed> $fields */
    private function save(Cohort $cohort, array $fields): Cohort
    {
        foreach (['starts_at', 'ends_at'] as $field) {
            if (isset($fields[$field])) {
                $fields[$field] = Carbon::parse($fields[$field])->utc();
            }
        }
        $cohort->fill($fields);
        $starts = $cohort->starts_at;
        $ends = $cohort->ends_at;
        if ($starts !== null && $ends !== null && $starts->greaterThanOrEqualTo($ends)) {
            throw ValidationException::withMessages(['ends_at' => 'The cohort must end after it starts.']);
        }
        $cohort->save();

        return $cohort->refresh();
    }
}
