<?php

namespace App\Providers;

use App\Http\Controllers\BadgeRewardRuleController;
use App\Models\User;
use App\Services\AccessPolicy;
use App\Services\AnnouncementAudience;
use App\Services\ResourceLibrary;
use App\Services\StructuredContent;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

final class AccessServiceProvider extends ServiceProvider
{
    public function boot(AccessPolicy $policies): void
    {
        foreach ([
            'manage-taxonomies', 'manage-cohorts', 'manage-notification-templates', 'manage-badge-definitions',
            'manage-badge-rewards', 'award-badges', 'manage-course-prerequisites', 'manage-course-prerequisite-overrides',
            'publish-course', 'manage-media', 'manage-own-media', AnnouncementAudience::MANAGE, StructuredContent::MANAGE, ResourceLibrary::MANAGE,
            'operate-accounts', 'view-user-directory', 'view-security-audit', 'manage-site-settings', 'manage-enrollments',
            'manage-runtime', 'moderate-communications', 'manage-support', 'view-reports', 'manage-exports', 'manage-data-operations',
        ] as $ability) {
            Gate::define($ability, fn (Authenticatable $actor): bool => $actor instanceof User && $policies->allows($actor, $ability));
        }

        Gate::define('manage-courses', fn (Authenticatable $actor, ?string $courseId = null, ?string $moduleId = null, bool $read = false): bool => $actor instanceof User && $policies->managesCourse($actor, $courseId, $moduleId, $read));
        Gate::define('assign-course-instructor', fn (Authenticatable $actor, ?string $id): bool => $actor instanceof User && $policies->allows($actor, 'assign-course-instructor')
                && ($id === null || $policies->eligible($id, 'instructor')));
        Gate::define('assign-cohort-learner', fn (Authenticatable $actor, string $id): bool => $actor instanceof User && $policies->allows($actor, 'assign-cohort-learner') && $policies->eligible($id, 'learner'));
        Gate::define('access-announcements-admin', fn (Authenticatable $actor): bool => $actor instanceof User
            && ($policies->allows($actor, AnnouncementAudience::MANAGE) || $policies->allows($actor, AnnouncementAudience::MANAGE_ASSIGNED)));
        Gate::define('access-media-library', fn (Authenticatable $actor): bool => $actor instanceof User
            && ($policies->allows($actor, 'manage-media') || $policies->allows($actor, 'manage-own-media')));
        Gate::define(BadgeRewardRuleController::ASSIGN_RESOURCE, fn (Authenticatable $actor, string $id): bool => $actor instanceof User
            && $policies->allows($actor, 'manage-badge-rewards')
            && DB::table('biophlo.resources')->where('id', $id)->where('status', 'published')->whereNotNull('asset_media_id')->exists());
        Gate::define(BadgeRewardRuleController::ASSIGN_COURSE, fn (Authenticatable $actor, string $id): bool => $actor instanceof User
            && $policies->allows($actor, 'manage-badge-rewards')
            && DB::table('biophlo.courses')->where('id', $id)->where('status', 'published')->whereNotNull('current_version_id')->exists());
    }
}
