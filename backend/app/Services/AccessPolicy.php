<?php

namespace App\Services;

use App\Models\CourseModule;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AccessPolicy
{
    public function allows(User $actor, string $permission): bool
    {
        return $actor->status === 'active' && $actor->hasVerifiedEmail()
            && $this->roleLinks($actor)->join('biophlo.role_permissions as grants', 'grants.role_id', '=', 'links.role_id')
                ->where('grants.permission_key', $permission)->exists();
    }

    public function hasRole(User $user, string ...$roles): bool
    {
        return $this->roleLinks($user)->join('biophlo.roles as roles', 'roles.id', '=', 'links.role_id')
            ->whereIn('roles.key', $roles)->exists();
    }

    public function staff(User $user): bool
    {
        return $this->hasRole($user, 'owner', 'admin', 'instructor');
    }

    public function managesCourse(User $actor, ?string $courseId, ?string $moduleId, bool $read): bool
    {
        if ($this->allows($actor, 'manage-courses')) {
            return true;
        }
        if (! $this->allows($actor, 'edit-assigned-courses')) {
            return false;
        }
        if ($courseId === null && $moduleId !== null) {
            $courseId = CourseModule::query()->find($moduleId)?->course_id;
            if ($courseId === null) {
                return false;
            }
        }
        if ($courseId === null) {
            return $read;
        }

        return $this->assignments($actor)->where('course_id', $courseId)->exists();
    }

    public function assignments(User $actor): Builder
    {
        return DB::table('biophlo.course_instructors')->where('instructor_id', $actor->id);
    }

    public function eligible(string $id, string $role): bool
    {
        $user = User::query()->find($id);

        return $user !== null && $user->status === 'active' && $user->hasVerifiedEmail() && $this->hasRole($user, $role);
    }

    private function roleLinks(User $user): Builder
    {
        return DB::table('biophlo.user_roles as links')->where('links.user_id', $user->id);
    }
}
