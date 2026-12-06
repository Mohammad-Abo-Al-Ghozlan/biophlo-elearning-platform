<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use stdClass;

final class CommunicationPolicy
{
    public function __construct(private readonly AccessPolicy $access, private readonly LearningAccess $learning) {}

    public function instructor(User $actor, string $course): bool
    {
        return $actor->status === 'active' && $actor->hasVerifiedEmail() && $this->access->hasRole($actor, 'instructor')
            && $this->access->assignments($actor)->where('course_id', $course)->exists();
    }

    public function course(User $actor, string $course): bool
    {
        return $this->learner($actor, $course) || $this->instructor($actor, $course);
    }

    public function learner(User $actor, string $course): bool
    {
        return $this->learning->canStudy($actor, $course) && DB::table('biophlo.courses')->where('id', $course)
            ->where('status', 'published')->whereNotNull('current_version_id')->exists();
    }

    public function direct(User $actor, stdClass $thread): bool
    {
        if (! in_array($actor->id, [$thread->learner_id, $thread->assignee_id], true)) {
            return false;
        }
        $learner = User::query()->find($thread->learner_id);
        $instructor = User::query()->find($thread->assignee_id);

        return $learner !== null && $instructor !== null && $this->learner($learner, $thread->course_id)
            && $this->instructor($instructor, $thread->course_id);
    }

    public function support(User $actor, stdClass $thread): bool
    {
        return $thread->learner_id === $actor->id
            || ($this->access->allows($actor, 'manage-support')
                && ($thread->assignee_id === $actor->id || $this->access->hasRole($actor, 'owner')));
    }
}
