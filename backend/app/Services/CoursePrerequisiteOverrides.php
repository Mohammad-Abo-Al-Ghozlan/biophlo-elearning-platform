<?php

namespace App\Services;

use App\Enums\PrerequisiteOverrideDecision;
use App\Models\Course;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

final class CoursePrerequisiteOverrides
{
    private const TABLE = 'biophlo.course_prerequisite_override_events';

    private const FIELDS = [
        'id', 'course_id', 'learner_id', 'actor_id', 'prerequisites_version', 'decision', 'reason', 'created_at',
    ];

    public function __construct(private readonly CoursePrerequisiteGraph $graph) {}

    /** @return array<string, mixed> */
    public function history(string $courseId, string $learnerId, int $page, int $pageSize): array
    {
        Course::query()->findOrFail($courseId);
        User::query()->findOrFail($learnerId);
        $events = $this->events($courseId, $learnerId)->orderByDesc('record_order')
            ->paginate(perPage: $pageSize, columns: self::FIELDS, page: $page);

        return [
            'data' => $events->items(),
            'meta' => ['page' => $events->currentPage(), 'per_page' => $events->perPage(), 'total' => $events->total()],
        ];
    }

    public function record(
        User $actor,
        string $courseId,
        string $learnerId,
        int $expectedVersion,
        PrerequisiteOverrideDecision $decision,
        string $reason,
    ): stdClass {
        return $this->graph->writeLocked(function () use ($actor, $courseId, $learnerId, $expectedVersion, $decision, $reason): stdClass {
            $course = Course::query()->sharedLock()->findOrFail($courseId);
            $set = $this->graph->snapshot($course->id);
            $this->graph->requireVersion($set, $expectedVersion);
            $learner = User::query()->sharedLock()->findOrFail($learnerId);
            $last = $this->latest($course->id, $learner->id);

            if ($decision === PrerequisiteOverrideDecision::Grant) {
                abort_if($course->status === 'archived' || $set->requiredCourseIds === [], 409, 'This course has no waivable prerequisites.');
                if (! $this->isEligibleLearner($learner)) {
                    throw ValidationException::withMessages(['learner_id' => 'Select an active, verified learner.']);
                }
                abort_if($this->isGrantForVersion($last, $set->version), 409, 'An exception already applies to these prerequisites.');
                $version = $set->version;
            } else {
                abort_unless($last?->decision === PrerequisiteOverrideDecision::Grant->value, 409, 'There is no prerequisite exception to revoke.');
                $version = (int) $last->prerequisites_version;
            }

            $id = (string) Str::uuid7();
            DB::table(self::TABLE)->insert([
                'id' => $id,
                'course_id' => $course->id,
                'learner_id' => $learner->id,
                'actor_id' => $actor->id,
                'prerequisites_version' => $version,
                'decision' => $decision->value,
                'reason' => trim($reason),
            ]);

            return DB::table(self::TABLE)->where('id', $id)->firstOrFail(self::FIELDS);
        });
    }

    public function covers(CoursePrerequisiteSet $snapshot, string $learnerId): bool
    {
        return $this->isGrantForVersion($this->latest($snapshot->courseId, $learnerId), $snapshot->version);
    }

    private function isEligibleLearner(User $user): bool
    {
        return $user->status === 'active' && $user->hasVerifiedEmail()
            && DB::table('biophlo.user_roles as memberships')
                ->join('biophlo.roles as roles', 'roles.id', '=', 'memberships.role_id')
                ->where('memberships.user_id', $user->id)->where('roles.key', 'learner')->exists();
    }

    private function events(string $courseId, string $learnerId): Builder
    {
        return DB::table(self::TABLE)->where('course_id', $courseId)->where('learner_id', $learnerId);
    }

    private function latest(string $courseId, string $learnerId): ?stdClass
    {
        return $this->events($courseId, $learnerId)->orderByDesc('record_order')->first(['decision', 'prerequisites_version']);
    }

    private function isGrantForVersion(?stdClass $event, int $version): bool
    {
        return $event?->decision === PrerequisiteOverrideDecision::Grant->value
            && (int) $event->prerequisites_version === $version;
    }
}
