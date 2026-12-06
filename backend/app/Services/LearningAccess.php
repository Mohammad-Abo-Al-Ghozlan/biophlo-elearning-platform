<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class LearningAccess
{
    public function __construct(
        private readonly CoursePrerequisiteAccess $prerequisites,
        private readonly CoursePrerequisiteGraph $graph,
        private readonly AccessPolicy $policy,
        private readonly SecurityAudit $audit,
        private readonly AnalyticsEvents $analytics,
    ) {}

    public function enrollmentQuery(): Builder
    {
        return DB::table('biophlo.enrollments as e');
    }

    public function grantQuery(): Builder
    {
        return DB::table('biophlo.access_grants');
    }

    public function currentGrants(): Builder
    {
        $now = now()->utc();

        return $this->grantQuery()->whereNull('revoked_at')->where('starts_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    public function canStudy(User $learner, string $courseId): bool
    {
        return $learner->status === 'active' && $learner->hasVerifiedEmail()
            && $this->enrollmentQuery()->where('learner_id', $learner->id)->where('course_id', $courseId)
                ->whereIn('e.id', $this->currentGrants()->select('enrollment_id'))->exists();
    }

    public function release(string $courseId, ?string $pinnedVersion = null): stdClass
    {
        $query = DB::table('biophlo.courses as c')->where('c.id', $courseId)->where('c.status', 'published')
            ->whereNotNull('c.current_version_id')
            ->join('biophlo.course_versions as v', 'v.course_id', '=', 'c.id')
            ->select('v.id', 'v.course_id', 'v.snapshot', 'c.slug', 'c.current_version_id');
        if ($pinnedVersion === null) {
            $query->whereColumn('v.id', 'c.current_version_id');
        } else {
            $query->where('v.id', $pinnedVersion);
        }

        return $query->firstOrFail();
    }

    /** @return array<string, mixed> */
    public function snapshot(stdClass $release): array
    {
        return json_decode($release->snapshot, true, flags: JSON_THROW_ON_ERROR);
    }

    public function assertRequirements(User $learner, stdClass $release): void
    {
        $requirements = $this->snapshot($release)['prerequisites'] ?? [];
        $this->prerequisites->assertSatisfied($learner, new CoursePrerequisiteSet(
            $release->course_id, (int) ($requirements['version'] ?? 0), $requirements['prerequisite_course_ids'] ?? [],
        ));
    }

    public function grant(User $issuer, string $learnerId, string $courseId, string $requestId, Carbon $starts, ?Carbon $ends, string $reason, string $source = 'manual'): stdClass
    {
        return $this->graph->readLocked(function () use ($issuer, $learnerId, $courseId, $requestId, $starts, $ends, $reason, $source): stdClass {
            $course = DB::table('biophlo.courses')->where('id', $courseId)->lockForUpdate()->firstOrFail();
            $existing = $this->grantQuery()->where(['issued_by' => $issuer->id, 'source' => $source, 'request_id' => $requestId])
                ->join('biophlo.enrollments as e', 'e.id', '=', 'access_grants.enrollment_id')
                ->first(['access_grants.*', 'e.course_id', 'e.learner_id']);
            if ($existing !== null) {
                abort_unless($existing->course_id === $courseId && $existing->learner_id === $learnerId && $existing->reason === $reason, 409);

                return $existing;
            }
            abort_unless($this->policy->eligible($learnerId, 'learner'), 422, 'Select an active verified learner.');
            $learner = User::query()->findOrFail($learnerId);
            $release = $this->release($courseId);
            $this->assertRequirements($learner, $release);
            $published = $this->snapshot($release)['course'];
            $start = $starts->utc();
            $end = $ends?->utc();
            abort_if($end !== null && ($end->lessThanOrEqualTo($start) || $end->lessThanOrEqualTo(now())), 422);
            if ($source === 'manual') {
                abort_if(isset($published['enrollment_opens_at']) && $start->lessThan(Carbon::parse($published['enrollment_opens_at'])), 409, 'Enrollment has not opened.');
                abort_if(isset($published['enrollment_closes_at']) && $start->greaterThanOrEqualTo(Carbon::parse($published['enrollment_closes_at'])), 409, 'Enrollment is closed.');
            }
            $enrollments = DB::table('biophlo.enrollments')->where('course_id', $courseId);
            $enrollment = (clone $enrollments)->where('learner_id', $learnerId)->first();
            $overlapping = $this->grantQuery()->whereNull('revoked_at')
                ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $start));
            if ($end !== null) {
                $overlapping->where('starts_at', '<', $end);
            }
            $activeSeats = (clone $enrollments)->whereIn('id', (clone $overlapping)->select('enrollment_id'));
            if (isset($published['seat_limit']) && ! (clone $activeSeats)->where('learner_id', $learnerId)->exists()) {
                abort_if($activeSeats->count() >= (int) $published['seat_limit'], 409, 'Course capacity is full.');
            }
            $enrollmentId = $enrollment->id ?? (string) Str::uuid7();
            if ($enrollment !== null && $source === 'manual') {
                abort_if((clone $overlapping)->where('enrollment_id', $enrollmentId)->where('source', 'manual')->exists(), 409, 'A manual grant already covers this period.');
            }
            if ($enrollment === null) {
                DB::table('biophlo.enrollments')->insert(['id' => $enrollmentId, 'course_id' => $course->id, 'learner_id' => $learnerId]);
                $this->analytics->learning('enrollment', $enrollmentId, $course->id, now());
            }
            $id = (string) Str::uuid7();
            $this->grantQuery()->insert([
                'id' => $id, 'enrollment_id' => $enrollmentId, 'issued_by' => $issuer->id,
                'request_id' => $requestId, 'source' => $source, 'reason' => $reason, 'starts_at' => $start, 'ends_at' => $end,
            ]);
            $this->audit->write('learning.granted', $issuer->id, $learnerId, ['course_id' => $courseId, 'source' => $source, 'reason' => $reason]);

            return $this->grantQuery()->where('id', $id)->firstOrFail();
        });
    }

    public function revoke(User $actor, string $id, string $reason): void
    {
        DB::transaction(function () use ($actor, $id, $reason): void {
            $grant = $this->grantQuery()->join('biophlo.enrollments as e', 'e.id', '=', 'access_grants.enrollment_id')
                ->where('access_grants.id', $id)->firstOrFail(['e.course_id', 'e.learner_id']);
            DB::table('biophlo.courses')->where('id', $grant->course_id)->lockForUpdate()->firstOrFail(['id']);
            if ($this->grantQuery()->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => now()->utc()]) === 1) {
                $this->audit->write('learning.revoked', $actor->id, $grant->learner_id, ['course_id' => $grant->course_id, 'reason' => $reason]);
            }
        });
    }
}
