<?php

namespace App\Services;

use App\Contracts\TrustedCourseCompletions;

final class NoTrustedCourseCompletions implements TrustedCourseCompletions
{
    public function hasCompletedAll(string $learnerId, array $courseIds): bool
    {
        return $courseIds === [];
    }
}
