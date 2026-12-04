<?php

namespace App\Contracts;

interface TrustedCourseCompletions
{
    /**
     * Read only server-verified completions for the learner; never trust client status, scores or prototype storage.
     *
     * @param  list<string>  $courseIds
     */
    public function hasCompletedAll(string $learnerId, array $courseIds): bool;
}
