<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseModule;
use App\Models\Taxonomy;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CoursePublication
{
    public function __construct(
        private readonly CoursePrerequisiteGraph $graph,
        private readonly AccessPolicy $access,
    ) {}

    /** @return array<string, mixed> */
    public function transition(string $id, User $actor, string $action, ?Carbon $at): array
    {
        return $this->locked($id, function (Course $course) use ($actor, $action, $at): array {
            $states = match ($action) {
                'review' => ['draft'],
                'draft' => ['review', 'scheduled', 'published'],
                'schedule', 'publish' => ['draft', 'review', 'scheduled'],
                'archive' => ['draft', 'review', 'scheduled', 'published'],
                default => [],
            };
            if (($action === 'publish' && $course->status === 'published') || ($action === 'archive' && $course->status === 'archived')) {
                return $this->state($course);
            }
            abort_unless(in_array($course->status, $states, true), 409, 'That publication transition is not allowed.');

            if ($action === 'schedule' || $action === 'publish') {
                $snapshot = $this->snapshot($course);
                if ($action === 'publish') {
                    $this->release($course, $actor, $snapshot);
                } else {
                    if ($at === null || $at->lessThanOrEqualTo(now())) {
                        throw ValidationException::withMessages(['publish_at' => 'Select a future publication time.']);
                    }
                    $this->saveState($course, 'scheduled', [
                        'scheduled_publish_at' => $at->utc(), 'scheduled_by' => $actor->id,
                    ]);
                }
            } else {
                $this->saveState($course, $action === 'archive' ? 'archived' : $action);
            }

            return $this->state($course);
        });
    }

    /** @return array{published: int, returned_to_review: int} */
    public function publishDue(): array
    {
        $ids = Course::query()->where('status', 'scheduled')->where('scheduled_publish_at', '<=', now())
            ->orderBy('scheduled_publish_at')->orderBy('id')->limit(100)->pluck('id');
        $counts = ['published' => 0, 'returned_to_review' => 0];

        foreach ($ids as $id) {
            $result = $this->locked($id, function (Course $course): ?string {
                if ($course->status !== 'scheduled' || $course->scheduled_publish_at?->greaterThan(now()) !== false) {
                    return null;
                }
                $actor = $course->scheduled_by === null ? null : User::query()->find($course->scheduled_by);
                try {
                    if ($actor !== null && $this->access->allows($actor, 'publish-course')) {
                        $this->release($course, $actor, $this->snapshot($course));

                        return 'published';
                    }
                } catch (ValidationException) {
                    // Do not publish an invalid or no-longer-authorized release.
                }
                $this->saveState($course, 'review');

                return 'returned_to_review';
            });
            if ($result !== null) {
                $counts[$result]++;
            }
        }

        return $counts;
    }

    /**
     * @template T
     *
     * @param  Closure(Course): T  $operation
     * @return T
     */
    private function locked(string $id, Closure $operation): mixed
    {
        return $this->graph->readLocked(fn () => $operation(Course::query()->lockForUpdate()->findOrFail($id)));
    }

    /** @return array<string, mixed> */
    private function snapshot(Course $course): array
    {
        $course->load(['modules.lessons', 'taxonomies']);
        $requirements = $this->graph->snapshot($course->id);
        $errors = [];
        if (! is_string($course->short_description) || trim($course->short_description) === '') {
            $errors['short_description'] = 'Add a course summary before publishing.';
        }
        if ($course->modules->isEmpty() || $course->modules->contains(fn (CourseModule $module): bool => $module->lessons->isEmpty())) {
            $errors['outline'] = 'Add at least one module, with a lesson in every module.';
        }
        if ($course->taxonomies->contains(fn (Taxonomy $taxonomy): bool => ! $taxonomy->is_active)) {
            $errors['taxonomies'] = 'Replace archived taxonomy values before publishing.';
        }
        if ($requirements->requiredCourseIds !== [] && Course::query()->whereKey($requirements->requiredCourseIds)
            ->where('status', 'published')->whereNotNull('current_version_id')->count() !== count($requirements->requiredCourseIds)) {
            $errors['prerequisite_course_ids'] = 'Every prerequisite must have a published release.';
        }
        if ($course->instructor_id !== null && ! $this->access->eligible($course->instructor_id, 'instructor')) {
            $errors['instructor_id'] = 'The assigned instructor is no longer eligible.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'course' => $course->only([
                'id', 'slug', 'title', 'subtitle', 'short_description', 'description', 'locale', 'instructor_id', 'visibility', 'cover_media_id',
                'enrollment_opens_at', 'enrollment_closes_at', 'seat_limit', 'objectives', 'requirements', 'estimated_study_minutes',
                'assessment_strategy', 'meta_title', 'meta_description', 'canonical_url',
            ]),
            'taxonomies' => $course->taxonomies->sortBy('type')->values()->map(
                fn (Taxonomy $item): array => ['id' => $item->id, 'type' => $item->type->value, 'name' => $item->name, 'slug' => $item->slug],
            )->all(),
            'modules' => $course->modules->map(fn (CourseModule $module): array => $module->only(['id', 'title', 'description', 'position']) + [
                'lessons' => $module->lessons->map(fn ($lesson): array => $lesson->only([
                    'id', 'title', 'type', 'duration_seconds', 'position', 'preview_enabled',
                ]))->all(),
            ])->all(),
            'prerequisites' => $requirements->toArray(),
        ];
    }

    /** @param array<string, mixed> $snapshot */
    private function release(Course $course, User $actor, array $snapshot): void
    {
        $version = (int) DB::table('biophlo.course_versions')->where('course_id', $course->id)->max('version') + 1;
        $id = (string) Str::uuid7();
        DB::table('biophlo.course_versions')->insert([
            'id' => $id, 'course_id' => $course->id, 'published_by' => $actor->id, 'cover_media_id' => $course->cover_media_id,
            'version' => $version, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);
        $this->saveState($course, 'published', ['current_version_id' => $id]);
    }

    /** @param array<string, mixed> $fields */
    private function saveState(Course $course, string $status, array $fields = []): void
    {
        DB::select('SELECT biophlo.set_course_publication_state(?, ?, ?, ?, ?)', [
            $course->id, $status, $fields['current_version_id'] ?? null,
            $fields['scheduled_publish_at'] ?? null, $fields['scheduled_by'] ?? null,
        ]);
        $course->refresh();
    }

    /** @return array<string, mixed> */
    private function state(Course $course): array
    {
        return $course->only(['id', 'status', 'current_version_id', 'scheduled_publish_at', 'updated_at']);
    }
}
