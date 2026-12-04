<?php

namespace App\Services;

use App\Models\Course;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CoursePrerequisiteGraph
{
    // Application-local two-key lock; take it before any course row locks.
    public const LOCK_NAMESPACE = 771109;

    public const LOCK_KEY = 5;

    public function snapshot(string $courseId): CoursePrerequisiteSet
    {
        return $this->readLocked(function () use ($courseId): CoursePrerequisiteSet {
            $course = Course::query()->sharedLock()->findOrFail($courseId);

            return $this->loadSet($course->id);
        });
    }

    /** @param list<string> $prerequisiteIds */
    public function replace(string $courseId, int $expectedVersion, array $prerequisiteIds): CoursePrerequisiteSet
    {
        return $this->writeLocked(function () use ($courseId, $expectedVersion, $prerequisiteIds): CoursePrerequisiteSet {
            $course = Course::query()->sharedLock()->findOrFail($courseId);
            abort_unless($course->status === 'draft', 409, 'Only draft course prerequisites can be edited.');
            $current = $this->loadSet($course->id);
            $this->requireVersion($current, $expectedVersion);

            $ids = array_map(strtolower(...), $prerequisiteIds);
            sort($ids, SORT_STRING);
            if (in_array($course->id, $ids, true)) {
                throw ValidationException::withMessages(['prerequisite_course_ids' => 'A course cannot require itself.']);
            }
            if ($ids === $current->requiredCourseIds) {
                return $current;
            }

            $targets = Course::query()->whereKey($ids)->where('status', '!=', 'archived')
                ->orderBy('id')->sharedLock()->pluck('id')->all();
            if ($ids !== $targets) {
                throw ValidationException::withMessages(['prerequisite_course_ids' => 'Select a distinct, available course for each prerequisite.']);
            }
            if ($this->wouldCreateCycle($course->id, $ids)) {
                throw ValidationException::withMessages(['prerequisite_course_ids' => 'These prerequisites would create a cycle.']);
            }

            $edges = DB::table('biophlo.course_prerequisites');
            $edges->where('course_id', $course->id)->delete();
            if ($ids !== []) {
                DB::table('biophlo.course_prerequisites')->insert(array_map(
                    fn (string $id): array => ['course_id' => $course->id, 'prerequisite_course_id' => $id],
                    $ids,
                ));
            }

            $version = $current->version + 1;
            DB::table('biophlo.course_prerequisite_revisions')->upsert(
                ['course_id' => $course->id, 'version' => $version],
                ['course_id'],
                ['version'],
            );

            return new CoursePrerequisiteSet($course->id, $version, $ids);
        });
    }

    public function requireVersion(CoursePrerequisiteSet $set, int $expectedVersion): void
    {
        abort_unless($set->version === $expectedVersion, 409, 'The prerequisites have changed. Reload them before saving.');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function readLocked(Closure $work): mixed
    {
        return DB::transaction(function () use ($work): mixed {
            DB::select('SELECT pg_advisory_xact_lock_shared(?, ?)', [self::LOCK_NAMESPACE, self::LOCK_KEY]);

            return $work();
        });
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function writeLocked(Closure $work): mixed
    {
        return DB::transaction(function () use ($work): mixed {
            DB::select('SELECT pg_advisory_xact_lock(?, ?)', [self::LOCK_NAMESPACE, self::LOCK_KEY]);

            return $work();
        });
    }

    private function loadSet(string $courseId): CoursePrerequisiteSet
    {
        $version = DB::table('biophlo.course_prerequisite_revisions')->where('course_id', $courseId)->value('version');
        /** @var list<string> $ids */
        $ids = DB::table('biophlo.course_prerequisites')->where('course_id', $courseId)
            ->orderBy('prerequisite_course_id')->pluck('prerequisite_course_id')->all();

        return new CoursePrerequisiteSet($courseId, (int) $version, $ids);
    }

    /** @param list<string> $ids */
    private function wouldCreateCycle(string $courseId, array $ids): bool
    {
        if ($ids === []) {
            return false;
        }

        // UNION deduplicates visited IDs, so shared paths don't multiply the traversal.
        $seeds = implode(', ', array_fill(0, count($ids), '(?::uuid)'));

        return DB::scalar(<<<SQL
            WITH RECURSIVE reachable(id) AS (
                VALUES $seeds
                UNION
                SELECT edge.prerequisite_course_id
                FROM biophlo.course_prerequisites AS edge
                JOIN reachable AS r ON r.id = edge.course_id
            )
            SELECT 1 FROM reachable WHERE id = ?::uuid LIMIT 1
            SQL, [...$ids, $courseId]) !== null;
    }
}
