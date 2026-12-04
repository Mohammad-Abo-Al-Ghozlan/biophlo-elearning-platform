<?php

namespace App\Services;

use App\Contracts\TrustedCourseCompletions;
use App\Models\User;

final class CoursePrerequisiteAccess
{
    public function __construct(
        private readonly CoursePrerequisiteGraph $graph,
        private readonly CoursePrerequisiteOverrides $overrides,
        private readonly TrustedCourseCompletions $completions,
    ) {}

    /**
     * Accept only a persisted, server-selected release snapshot from the launch workflow.
     * This check does not establish enrollment, entitlement, or release visibility.
     */
    public function assertSatisfied(User $learner, CoursePrerequisiteSet $release): void
    {
        abort_unless($learner->status === 'active' && $learner->hasVerifiedEmail(), 403, 'An active, verified account is required.');
        if ($release->requiredCourseIds === []) {
            return;
        }

        $this->graph->readLocked(function () use ($learner, $release): void {
            $satisfied = $this->overrides->covers($release, $learner->id)
                || $this->completions->hasCompletedAll($learner->id, $release->requiredCourseIds);
            abort_unless($satisfied, 403, 'Course prerequisites have not been satisfied.');
        });
    }
}
