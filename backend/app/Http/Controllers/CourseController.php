<?php

namespace App\Http\Controllers;

use App\Http\Requests\CourseWriteRequest;
use App\Http\Resources\CourseResource;
use App\Models\Course;
use App\Models\Taxonomy;
use App\Models\User;
use App\Services\AccessPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class CourseController
{
    public const ASSIGN_INSTRUCTOR = 'assign-course-instructor';

    public function index(Request $request, AccessPolicy $policies): JsonResponse
    {
        $paging = Validator::make($request->query(), [
            'page' => ['sometimes', 'required', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,100'],
        ])->validate();

        $query = Course::query()->with('taxonomies')->orderByDesc('updated_at')->orderByDesc('id');
        $actor = $request->user();
        if ($actor instanceof User && ! $policies->allows($actor, 'manage-courses')) {
            $query->whereIn('id', $policies->assignments($actor)->select('course_id'));
        }
        $page = $query
            ->paginate(perPage: (int) ($paging['per_page'] ?? 50), page: (int) ($paging['page'] ?? 1));

        return response()->json([
            'data' => CourseResource::collection($page->getCollection()),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(string $id): CourseResource
    {
        return new CourseResource(Course::query()->with('taxonomies')->findOrFail($id));
    }

    public function store(CourseWriteRequest $request): JsonResponse
    {
        $course = DB::transaction(fn (): Course => $this->save(new Course, $request->validated()));

        return (new CourseResource($course))->response()->setStatusCode(201);
    }

    public function update(CourseWriteRequest $request, string $id): CourseResource
    {
        $course = DB::transaction(fn (): Course => $this->save($this->lockDraft($id), $request->validated()));

        return new CourseResource($course);
    }

    public function destroy(string $id): JsonResponse|Response
    {
        try {
            DB::transaction(fn () => $this->lockDraft($id)->delete());
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() !== '23503') {
                throw $exception;
            }

            return response()->json(['message' => 'This course is still in use.'], 409);
        }

        return response()->noContent();
    }

    private function lockDraft(string $id): Course
    {
        $course = Course::query()->lockForUpdate()->findOrFail($id);
        abort_if($course->status !== 'draft', 409, 'Only draft courses can be edited or deleted here.');

        return $course;
    }

    /** @param array<string, mixed> $fields */
    private function save(Course $course, array $fields): Course
    {
        if (array_key_exists('instructor_id', $fields)) {
            $fields['instructor_id'] = $fields['instructor_id'] === null ? null : strtolower($fields['instructor_id']);
            if ($fields['instructor_id'] !== $course->instructor_id
                && Gate::denies(self::ASSIGN_INSTRUCTOR, [$fields['instructor_id'], $course])) {
                throw ValidationException::withMessages(['instructor_id' => 'Select an eligible instructor.']);
            }
        }

        foreach (['enrollment_opens_at', 'enrollment_closes_at'] as $field) {
            if (isset($fields[$field])) {
                $fields[$field] = Carbon::parse($fields[$field])->utc();
            }
        }

        $priorInstructor = $course->instructor_id;
        $course->fill(Arr::only($fields, $course->getFillable()));
        $opens = $course->enrollment_opens_at;
        $closes = $course->enrollment_closes_at;
        if ($opens !== null && $closes !== null && $opens->greaterThanOrEqualTo($closes)) {
            throw ValidationException::withMessages(['enrollment_closes_at' => 'Enrollment must close after it opens.']);
        }

        // Taxonomy-only edits also count as changes to the draft.
        $course->setUpdatedAt($course->freshTimestamp());
        try {
            $course->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'This course slug is already in use.']);
        }

        if ($priorInstructor !== $course->instructor_id) {
            if ($priorInstructor !== null) {
                DB::table('biophlo.course_instructors')->where('course_id', $course->id)
                    ->where('instructor_id', $priorInstructor)->delete();
            }
            if ($course->instructor_id !== null) {
                DB::table('biophlo.course_instructors')->insertOrIgnore([
                    'course_id' => $course->id, 'instructor_id' => $course->instructor_id,
                ]);
            }
        }
        $this->saveTaxonomies($course, $fields);

        return $course->refresh()->load('taxonomies');
    }

    /** @param array<string, mixed> $fields */
    private function saveTaxonomies(Course $course, array $fields): void
    {
        $current = $course->taxonomies()->get()->keyBy(fn (Taxonomy $taxonomy): string => $taxonomy->type->value);
        foreach (Course::TAXONOMY_TYPES as $field => $type) {
            if (! array_key_exists($field, $fields)) {
                continue;
            }

            $key = ['course_id' => $course->id, 'taxonomy_type' => $type->value];
            $links = DB::table('biophlo.course_taxonomies');
            if ($fields[$field] === null) {
                $links->where($key)->delete();

                continue;
            }

            $id = strtolower($fields[$field]);
            if ($current->get($type->value)?->id === $id) {
                continue;
            }

            // Serialize new assignments with taxonomy archival and deletion.
            $taxonomy = Taxonomy::query()->whereKey($id)->where('type', $type->value)
                ->where('is_active', true)->sharedLock()->first();
            if ($taxonomy === null) {
                throw ValidationException::withMessages([$field => 'Select an active value of the expected taxonomy type.']);
            }

            $links->upsert([...$key, 'taxonomy_id' => $taxonomy->id], ['course_id', 'taxonomy_type'], ['taxonomy_id']);
        }
    }
}
