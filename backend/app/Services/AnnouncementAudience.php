<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\Cohort;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AnnouncementAudience
{
    public const MANAGE = 'manage-announcements';

    public const MANAGE_ASSIGNED = 'manage-assigned-announcements';

    public function __construct(private readonly AccessPolicy $access) {}

    /** @return Builder<Announcement> */
    public function managedBy(User $actor): Builder
    {
        $query = Announcement::query();
        if (! $this->access->allows($actor, self::MANAGE)) {
            abort_unless($this->access->allows($actor, self::MANAGE_ASSIGNED), 403);
            $query->whereIn('course_id', $this->access->assignments($actor)->select('course_id'));
        }

        return $query;
    }

    public function canManage(User $actor, ?string $courseId): bool
    {
        return $this->access->allows($actor, self::MANAGE)
            || ($courseId !== null && $this->access->allows($actor, self::MANAGE_ASSIGNED)
                && $this->access->assignments($actor)->where('course_id', $courseId)->exists());
    }

    /** @return Builder<Announcement> */
    public function visibleTo(User $learner): Builder
    {
        abort_unless($this->access->allows($learner, 'use-learning'), 403);
        $now = now()->toIso8601String();
        $roster = DB::table('biophlo.cohort_members as members')
            ->join('biophlo.cohorts as cohorts', 'cohorts.id', '=', 'members.cohort_id')
            ->where('members.learner_id', $learner->id)->where('cohorts.status', 'active')
            ->where(fn (Query $query) => $query->whereNull('cohorts.starts_at')->orWhere('cohorts.starts_at', '<=', $now))
            ->where(fn (Query $query) => $query->whereNull('cohorts.ends_at')->orWhere('cohorts.ends_at', '>', $now))
            ->where(function (Query $query): void {
                $query->whereExists(DB::table('biophlo.announcement_cohorts as targets')
                    ->whereColumn('targets.cohort_id', 'members.cohort_id')
                    ->whereColumn('targets.announcement_id', 'biophlo.announcements.id')
                    ->where('biophlo.announcements.audience_type', 'cohort'))
                    ->orWhereExists(DB::table('biophlo.course_announcement_cohorts as targets')
                        ->whereColumn('targets.cohort_id', 'members.cohort_id')
                        ->whereColumn('targets.course_id', 'biophlo.announcements.course_id'));
            });

        return Announcement::query()->where('status', 'published')->where('published_at', '<=', $now)
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
            ->whereExists($roster);
    }

    /** @param list<string> $cohortIds */
    public function validateCohorts(array $cohortIds): void
    {
        // Lock the matching rows so archival cannot race with writing the audience.
        $available = Cohort::query()->whereKey($cohortIds)->where('status', '<>', 'archived')
            ->orderBy('id')->sharedLock()->pluck('id')->all();
        if (array_diff($cohortIds, $available) !== []) {
            throw ValidationException::withMessages(['cohort_ids' => 'Select existing cohorts that are not archived.']);
        }
    }

    public function hasTargets(Announcement $announcement): bool
    {
        if ($announcement->course_id === null) {
            return $announcement->cohorts()->where('status', '<>', 'archived')->exists();
        }

        return $this->courseLinks($announcement->course_id)
            ->join('biophlo.cohorts as cohorts', 'cohorts.id', '=', 'cohort_id')
            ->where('cohorts.status', '<>', 'archived')->exists();
    }

    public function courseLinks(string $courseId): Query
    {
        return DB::table('biophlo.course_announcement_cohorts')->where('course_id', $courseId);
    }
}
