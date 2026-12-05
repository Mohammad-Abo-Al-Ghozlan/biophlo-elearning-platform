<?php

namespace App\Http\Controllers;

use App\Http\Requests\AnnouncementWriteRequest;
use App\Http\Resources\AnnouncementResource;
use App\Http\Resources\PaginatedResource;
use App\Models\Announcement;
use App\Models\Course;
use App\Models\User;
use App\Services\AnnouncementAudience;
use App\Services\AnnouncementPublication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AdminAnnouncementController
{
    private const RELATIONS = ['author:id,name', 'cohorts:id'];

    public function __construct(private readonly AnnouncementAudience $audience) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->audience->managedBy($this->actor($request))->with(self::RELATIONS)->latest('updated_at')->orderByDesc('id');

        return PaginatedResource::response($query, $request, AnnouncementResource::class);
    }

    public function show(Request $request, string $id): AnnouncementResource
    {
        $announcement = $this->audience->managedBy($this->actor($request))->with(self::RELATIONS)->findOrFail($id);

        return new AnnouncementResource($announcement);
    }

    public function store(AnnouncementWriteRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $announcement = DB::transaction(fn () => $this->saveDraft(
            (new Announcement)->forceFill(['author_id' => $actor->id]), $actor, $request->validated(),
        ));

        return (new AnnouncementResource($announcement))->response()->setStatusCode(201);
    }

    public function update(AnnouncementWriteRequest $request, string $id): AnnouncementResource
    {
        $actor = $this->actor($request);
        $announcement = DB::transaction(function () use ($request, $actor, $id): Announcement {
            $draft = $this->lockDraft($actor, $id);
            abort_unless($draft->version === (int) $request->validated('version'), 409, 'The announcement has changed.');
            $draft->version++;

            return $this->saveDraft($draft, $actor, $request->validated());
        });

        return new AnnouncementResource($announcement);
    }

    public function destroy(Request $request, string $id): Response
    {
        DB::transaction(fn () => $this->lockDraft($this->actor($request), $id)->delete());

        return response()->noContent();
    }

    public function publish(Request $request, string $id, AnnouncementPublication $publication): AnnouncementResource
    {
        $data = $request->validate([
            'action' => ['sometimes', 'required', 'in:publish,schedule,cancel'],
            'publish_at' => ['required_if:action,schedule', 'prohibited_unless:action,schedule', 'string', 'date', AnnouncementWriteRequest::INSTANT],
            'version' => ['sometimes', 'required', 'integer', 'min:1'],
        ]);
        $announcement = $publication->transition($this->actor($request), $id, $data['action'] ?? 'publish',
            isset($data['publish_at']) ? Carbon::parse($data['publish_at'])->utc() : null,
            isset($data['version']) ? (int) $data['version'] : null);

        return new AnnouncementResource($announcement->load(self::RELATIONS));
    }

    public function courseCohorts(string $courseId): JsonResponse
    {
        Course::query()->findOrFail($courseId);

        return response()->json(['data' => ['cohort_ids' => $this->audience->courseLinks($courseId)->orderBy('cohort_id')->pluck('cohort_id')]]);
    }

    public function replaceCourseCohorts(Request $request, string $courseId): JsonResponse
    {
        $data = $request->validate([
            'cohort_ids' => ['present', 'array', 'list', 'max:100'],
            'cohort_ids.*' => ['required', 'uuid', 'distinct:ignore_case'],
        ]);
        $cohortIds = array_map(strtolower(...), $data['cohort_ids']);
        sort($cohortIds);
        $courseId = strtolower($courseId);
        DB::transaction(function () use ($courseId, $cohortIds): void {
            Course::query()->lockForUpdate()->findOrFail($courseId);
            $this->audience->validateCohorts($cohortIds);
            $links = $this->audience->courseLinks($courseId);
            $links->whereNotIn('cohort_id', $cohortIds)->delete();
            if ($cohortIds !== []) {
                DB::table('biophlo.course_announcement_cohorts')->insertOrIgnore(array_map(
                    fn (string $cohortId): array => ['course_id' => $courseId, 'cohort_id' => $cohortId], $cohortIds,
                ));
            }
        });

        return response()->json(['data' => ['cohort_ids' => $cohortIds]]);
    }

    private function lockDraft(User $actor, string $id): Announcement
    {
        $announcement = $this->audience->managedBy($actor)->lockForUpdate()->findOrFail($id);
        abort_unless($announcement->status === 'draft', 409, 'Only drafts can be edited or deleted.');

        return $announcement;
    }

    /** @param array<string, mixed> $fields */
    private function saveDraft(Announcement $draft, User $actor, array $fields): Announcement
    {
        if (isset($fields['expires_at'])) {
            $fields['expires_at'] = Carbon::parse($fields['expires_at'])->utc();
        }

        if (isset($fields['audience_type'])) {
            $courseId = $fields['audience_type'] === 'course' ? strtolower($fields['course_id']) : null;
            abort_unless($this->audience->canManage($actor, $courseId), 403);
            if ($courseId !== null && Course::query()->sharedLock()->find($courseId, ['id']) === null) {
                throw ValidationException::withMessages(['course_id' => 'Select an existing course.']);
            }
            $cohortIds = array_map(strtolower(...), $fields['cohort_ids'] ?? []);
            $this->audience->validateCohorts($cohortIds);
            $fields['course_id'] = $courseId;
        } else {
            unset($fields['course_id']);
        }

        $draft->fill($fields)->save();
        if (isset($cohortIds)) {
            $draft->cohorts()->sync($cohortIds);
        }

        return $draft->refresh()->load(self::RELATIONS);
    }

    private function actor(Request $request): User
    {
        $actor = $request->user('web');
        abort_unless($actor instanceof User, 401);

        return $actor;
    }
}
