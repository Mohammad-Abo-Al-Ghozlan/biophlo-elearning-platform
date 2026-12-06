<?php

namespace App\Services\Runtime;

use App\Contracts\TrustedCourseCompletions;
use Illuminate\Support\Facades\DB;

final class TrustedProgress implements TrustedCourseCompletions
{
    /** @param list<string> $courseIds */
    public function hasCompletedAll(string $learnerId, array $courseIds): bool
    {
        return DB::table('biophlo.enrollments as e')->join('biophlo.learning_progress as p', 'p.enrollment_id', '=', 'e.id')
            ->where('e.learner_id', $learnerId)->whereIn('e.course_id', $courseIds)->whereNotNull('p.completed_at')
            ->count() === count(array_unique($courseIds));
    }
}
