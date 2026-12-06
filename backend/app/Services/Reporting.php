<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class Reporting
{
    public const TYPES = ['acquisition', 'enrollment', 'completion', 'engagement', 'course-performance'];

    public function __construct(private readonly AccessPolicy $access) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{from: string, to: string, course_id?: string, cohort_id?: string}
     */
    public function filters(array $input, string $type): array
    {
        $values = Validator::make($input, [
            'from' => 'sometimes|required|date_format:Y-m-d', 'to' => 'sometimes|required|date_format:Y-m-d',
            'course_id' => 'sometimes|required|uuid', 'cohort_id' => 'sometimes|required|uuid',
        ])->validate();
        $today = now()->utc()->startOfDay();
        $to = isset($values['to']) ? Carbon::parse($values['to'], 'UTC')->startOfDay() : $today;
        $from = isset($values['from']) ? Carbon::parse($values['from'], 'UTC')->startOfDay() : $to->copy()->subDays(29);
        if ($to->gt($today) || $from->gt($to) || $from->diffInDays($to) > 89) {
            throw ValidationException::withMessages(['from' => 'Select an inclusive UTC range of at most 90 days, ending no later than today.']);
        }
        if ($type === 'acquisition' && (isset($values['cohort_id']) || isset($values['course_id']))) {
            throw ValidationException::withMessages(['course_id' => 'Acquisition is aggregate-only and has no course or cohort breakdown.']);
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString()] + array_intersect_key($values, array_flip(['course_id', 'cohort_id']));
    }

    /** @param array{from: string, to: string, course_id?: string, cohort_id?: string} $filters */
    public function query(User $actor, string $type, array $filters): Builder
    {
        abort_unless(in_array($type, self::TYPES, true), 404);
        $global = $this->access->allows($actor, 'view-reports');
        abort_unless($global || ($type !== 'acquisition' && $this->access->allows($actor, 'view-assigned-reporting')), 403);
        $query = DB::table('biophlo.analytics_events as ev')->whereBetween('ev.day', [$filters['from'], $filters['to']]);
        if (! $global) {
            $query->whereIn('ev.course_id', $this->access->assignments($actor)->select('course_id'));
        }
        if (isset($filters['course_id'])) {
            $query->where('ev.course_id', $filters['course_id']);
        }
        if (isset($filters['cohort_id'])) {
            $query->whereExists(fn (Builder $member) => $member->selectRaw('1')->from('biophlo.enrollments as en')
                ->join('biophlo.cohort_members as cm', 'cm.learner_id', '=', 'en.learner_id')
                ->whereColumn('en.id', 'ev.enrollment_id')->where('cm.cohort_id', $filters['cohort_id']));
        }
        if ($type !== 'course-performance') {
            return $query->where('ev.type', $type)->selectRaw('ev.day, count(*)::integer AS total')
                ->groupBy('ev.day')->orderBy('ev.day');
        }

        return $query->join('biophlo.courses as c', 'c.id', '=', 'ev.course_id')
            ->leftJoin('biophlo.course_versions as v', 'v.id', '=', 'c.current_version_id')
            ->selectRaw(<<<'SQL'
                ev.course_id, v.snapshot -> 'course' ->> 'title' AS title,
                count(*) FILTER (WHERE ev.type = 'enrollment')::integer AS enrollments,
                count(*) FILTER (WHERE ev.type = 'completion')::integer AS completions,
                count(DISTINCT ev.enrollment_id) FILTER (WHERE ev.type = 'engagement')::integer AS engaged_enrollments
                SQL)
            ->groupBy('ev.course_id', 'v.id')->orderBy('ev.course_id');
    }

    /** @return array<string, string> */
    public function columns(string $type): array
    {
        return $type === 'course-performance'
            ? ['course_id' => 'Course ID', 'title' => 'Course title', 'enrollments' => 'Enrollment events', 'completions' => 'Completion events', 'engaged_enrollments' => 'Engaged enrollments']
            : ['day' => 'UTC date', 'total' => 'Total'];
    }
}
