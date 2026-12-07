<?php

use App\Http\Controllers\AdminAnnouncementController;
use App\Http\Controllers\BadgeDefinitionController;
use App\Http\Controllers\BadgeRewardRuleController;
use App\Http\Controllers\CohortController;
use App\Http\Controllers\CourseCatalogController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\CourseLessonController;
use App\Http\Controllers\CourseOutlineController;
use App\Http\Controllers\CoursePrerequisiteController;
use App\Http\Controllers\CoursePublicationController;
use App\Http\Controllers\CurrentIdentityController;
use App\Http\Controllers\InboxNotificationController;
use App\Http\Controllers\LearnerAnnouncementController;
use App\Http\Controllers\ManualBadgeAwardController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MediaLibraryController;
use App\Http\Controllers\NotificationTemplateController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\ResourceLibraryController;
use App\Http\Controllers\StructuredContentController;
use App\Http\Controllers\TaxonomyController;
use App\Http\Middleware\AuthJsonResponse;
use App\Http\Middleware\RequireAchievementPermission;
use App\Http\Middleware\RequireActiveIdentity;
use App\Http\Middleware\RequireCohortAccess;
use App\Http\Middleware\RequireCourseManager;
use App\Http\Middleware\RequireNotificationAccess;
use App\Http\Middleware\RequireTaxonomyManager;
use App\Services\AnnouncementAudience;
use App\Services\DeploymentChecks;
use App\Services\ResourceLibrary;
use App\Services\StructuredContent;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;

require __DIR__.'/platform.php';

Route::get('/health/ready', ReadinessController::class)->name('health.readiness');
Route::get('/health/scheduler', static function (DeploymentChecks $checks): JsonResponse {
    $ready = $checks->schedulerReady();

    return response()->json(['status' => $ready ? 'ok' : 'unavailable'], $ready ? 200 : 503, ['Cache-Control' => 'no-store, private']);
});
Route::get('/taxonomies', [TaxonomyController::class, 'index']);
Route::get('/site', [StructuredContentController::class, 'site']);
Route::get('/pages/{slug}', [StructuredContentController::class, 'page']);
Route::prefix('{library}')->where(['library' => 'resources|past-papers'])->name('library.')
    ->controller(ResourceLibraryController::class)->group(function (): void {
        Route::get('/', 'index')->name('index');
        Route::get('/{slug}', 'show')->name('show');
        Route::get('/{id}/download', 'download')->whereUuid('id')->name('download');
        Route::get('/{id}/file', 'file')->whereUuid('id')->middleware('signed:relative')->name('file');
    });
Route::prefix('admin/{library}')->where(['library' => 'resources|past-papers'])->name('admin.library.')
    ->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified', 'can:'.ResourceLibrary::MANAGE])
    ->controller(ResourceLibraryController::class)->group(function (): void {
        Route::get('/', 'adminIndex')->name('index');
        Route::post('/', 'store')->name('store');
        Route::get('/{id}', 'adminShow')->whereUuid('id')->name('show');
        Route::patch('/{id}', 'update')->whereUuid('id')->name('update');
        Route::post('/{id}/publish', 'publish')->whereUuid('id')->name('publish');
        Route::delete('/{id}', 'destroy')->whereUuid('id')->name('destroy');
    });
Route::get('/courses', [CourseCatalogController::class, 'index']);
Route::get('/courses/{slug}', [CourseCatalogController::class, 'show'])->where('slug', '(?=.{1,64}$)[a-z0-9]+(?:-[a-z0-9]+)*');
Route::get('/media/{id}/image', [MediaController::class, 'publicImage'])->whereUuid('id')->name('media.image');
Route::prefix('admin/media')->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified', 'can:access-media-library'])
    ->controller(MediaLibraryController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::get('/{id}', 'show')->whereUuid('id');
        Route::patch('/{id}', 'update')->whereUuid('id');
        Route::delete('/{id}', 'destroy')->whereUuid('id');
        Route::get('/{id}/references', 'references')->whereUuid('id')->can('manage-media');
    });
Route::middleware(RequireActiveIdentity::class.':verified')->controller(MediaController::class)->group(function (): void {
    Route::post('/admin/media/uploads', 'create');
    Route::post('/admin/media/uploads/{id}/content', 'receive')->whereUuid('id')->name('media.upload.receive');
    Route::get('/media/{id}/download', 'download')->whereUuid('id');
    Route::get('/media/{id}/file', 'file')->whereUuid('id')->middleware('signed:relative')->name('media.file');
});
Route::get('/me', CurrentIdentityController::class)
    ->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified'])
    ->name('identity.me');

Route::prefix('admin/content')
    ->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified', 'can:'.StructuredContent::MANAGE])
    ->controller(StructuredContentController::class)->group(function (): void {
        Route::get('/', 'inventory');
        Route::get('/pages/{slug}', 'draftPage');
        Route::put('/pages/{slug}', 'savePage');
        Route::post('/pages/{slug}/publish', 'publishPage');
        Route::get('/menus/{menuKey}', 'draftMenu');
        Route::put('/menus/{menuKey}', 'saveMenu');
        Route::post('/menus/{menuKey}/publish', 'publishMenu');
    });

Route::prefix('admin/announcements')
    ->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified', 'can:access-announcements-admin'])
    ->controller(AdminAnnouncementController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('/{id}', 'show')->whereUuid('id');
        Route::patch('/{id}', 'update')->whereUuid('id');
        Route::delete('/{id}', 'destroy')->whereUuid('id');
        Route::post('/{id}/publish', 'publish')->whereUuid('id');
    });

Route::prefix('admin/courses/{courseId}/announcement-cohorts')
    ->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified', 'can:'.AnnouncementAudience::MANAGE])
    ->controller(AdminAnnouncementController::class)->group(function (): void {
        Route::get('/', 'courseCohorts')->whereUuid('courseId');
        Route::put('/', 'replaceCourseCohorts')->whereUuid('courseId');
    });

Route::prefix('me/announcements')
    ->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified'])
    ->controller(LearnerAnnouncementController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::post('/read-all', 'readAll');
        Route::patch('/{id}', 'update')->whereUuid('id');
    });

Route::prefix('admin/courses/{courseId}')
    ->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified'])
    ->controller(CoursePrerequisiteController::class)
    ->group(function (): void {
        Route::get('/prerequisites', 'show')->whereUuid('courseId')
            ->can(CoursePrerequisiteController::MANAGE, 'courseId');
        Route::put('/prerequisites', 'replace')->whereUuid('courseId')
            ->can(CoursePrerequisiteController::MANAGE, 'courseId');
        Route::get('/prerequisite-overrides/{learnerId}', 'history')->whereUuid(['courseId', 'learnerId'])
            ->can(CoursePrerequisiteController::OVERRIDE, ['courseId', 'learnerId']);
        Route::post('/prerequisite-overrides/{learnerId}', 'recordOverride')->whereUuid(['courseId', 'learnerId'])
            ->can(CoursePrerequisiteController::OVERRIDE, ['courseId', 'learnerId']);
    });

Route::prefix('admin/courses/{id}')->middleware([RequireActiveIdentity::class.':verified', 'can:publish-course,id'])
    ->controller(CoursePublicationController::class)->group(function (): void {
        Route::post('/publish', 'transition')->whereUuid('id');
        Route::get('/versions', 'versions')->whereUuid('id');
    });

Route::prefix('me')
    ->middleware([AuthJsonResponse::class, RequireActiveIdentity::class.':verified', RequireNotificationAccess::class])
    ->controller(InboxNotificationController::class)
    ->group(function (): void {
        Route::get('/notifications', 'index');
        Route::post('/notifications/read-all', 'readAll');
        Route::patch('/notifications/{id}', 'update')->whereUuid('id');
        Route::delete('/notifications/{id}', 'dismiss')->whereUuid('id');
        Route::get('/notification-preferences', 'preferences');
        Route::patch('/notification-preferences', 'updatePreferences');
    });

Route::prefix('admin/notification-templates')
    ->middleware(RequireNotificationAccess::class.':'.RequireNotificationAccess::MANAGE_TEMPLATES)
    ->controller(NotificationTemplateController::class)
    ->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::get('/{id}', 'show')->whereUuid('id');
        Route::patch('/{id}', 'update')->whereUuid('id');
    });

foreach (['admin/achievements', 'admin/badges'] as $path) {
    Route::prefix($path)
        ->controller(BadgeDefinitionController::class)
        ->middleware(RequireAchievementPermission::class.':'.RequireAchievementPermission::MANAGE_BADGES)
        ->group(function (): void {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('/{id}', 'show')->whereUuid('id');
            Route::patch('/{id}', 'update')->whereUuid('id');
            Route::delete('/{id}', 'destroy')->whereUuid('id');
        });
}

foreach (['admin/badge-rewards', 'admin/reward-rules'] as $path) {
    Route::prefix($path)
        ->controller(BadgeRewardRuleController::class)
        ->middleware(RequireAchievementPermission::class.':'.RequireAchievementPermission::MANAGE_REWARDS)
        ->group(function (): void {
            Route::get('/', 'index');
            Route::post('/', 'store');
            Route::get('/{id}', 'show')->whereUuid('id');
            Route::patch('/{id}', 'update')->whereUuid('id');
            Route::delete('/{id}', 'destroy')->whereUuid('id');
        });
}

Route::post('/admin/badge-awards', ManualBadgeAwardController::class)
    ->middleware(RequireAchievementPermission::class.':'.RequireAchievementPermission::AWARD_BADGES);

Route::prefix('admin/cohorts')->group(function (): void {
    Route::middleware(RequireCohortAccess::class)->group(function (): void {
        Route::get('/', [CohortController::class, 'index']);
        Route::post('/', [CohortController::class, 'store']);
        Route::patch('/{id}', [CohortController::class, 'update'])->whereUuid('id');
        Route::delete('/{id}', [CohortController::class, 'destroy'])->whereUuid('id');
    });

    Route::middleware(RequireCohortAccess::class.':'.RequireCohortAccess::VIEW)->group(function (): void {
        Route::get('/{id}', [CohortController::class, 'show'])->whereUuid('id');
        Route::get('/{id}/members', [CohortController::class, 'members'])->whereUuid('id');
    });

    Route::middleware(RequireCohortAccess::class.':'.RequireCohortAccess::MANAGE_MEMBERS)->group(function (): void {
        Route::post('/{id}/members', [CohortController::class, 'addMembers'])->whereUuid('id');
        Route::delete('/{id}/members/{learnerId}', [CohortController::class, 'removeMember'])->whereUuid(['id', 'learnerId']);
    });
});

Route::prefix('admin/courses')
    ->middleware(RequireCourseManager::class)
    ->group(function (): void {
        Route::get('/', [CourseController::class, 'index']);
        Route::post('/', [CourseController::class, 'store']);
        Route::get('/{id}', [CourseController::class, 'show'])->whereUuid('id');
        Route::patch('/{id}', [CourseController::class, 'update'])->whereUuid('id');
        Route::delete('/{id}', [CourseController::class, 'destroy'])->whereUuid('id');

        Route::get('/{id}/outline', [CourseOutlineController::class, 'show'])->whereUuid('id');
        Route::put('/{id}/outline', [CourseOutlineController::class, 'replace'])->whereUuid('id')->name('admin.courses.outline.replace');
        Route::get('/{id}/modules', [CourseOutlineController::class, 'indexModules'])->whereUuid('id');
        Route::post('/{id}/modules', [CourseOutlineController::class, 'storeModule'])->whereUuid('id');
        Route::get('/{id}/modules/{moduleId}', [CourseOutlineController::class, 'showModule'])->whereUuid(['id', 'moduleId']);
        Route::patch('/{id}/modules/{moduleId}', [CourseOutlineController::class, 'updateModule'])->whereUuid(['id', 'moduleId']);
        Route::delete('/{id}/modules/{moduleId}', [CourseOutlineController::class, 'destroyModule'])->whereUuid(['id', 'moduleId']);
    });

Route::prefix('admin/modules/{moduleId}/lessons')
    ->middleware(RequireCourseManager::class)
    ->name('admin.modules.lessons.')
    ->group(function (): void {
        Route::get('/', [CourseLessonController::class, 'index'])->whereUuid('moduleId');
        Route::post('/', [CourseLessonController::class, 'store'])->whereUuid('moduleId')->name('store');
        Route::get('/{lessonId}', [CourseLessonController::class, 'show'])->whereUuid(['moduleId', 'lessonId']);
        Route::patch('/{lessonId}', [CourseLessonController::class, 'update'])->whereUuid(['moduleId', 'lessonId'])->name('update');
        Route::delete('/{lessonId}', [CourseLessonController::class, 'destroy'])->whereUuid(['moduleId', 'lessonId']);
    });

Route::prefix('admin/taxonomies/{type}')
    ->middleware(RequireTaxonomyManager::class)
    ->group(function (): void {
        Route::get('/', [TaxonomyController::class, 'adminIndex']);
        Route::post('/', [TaxonomyController::class, 'store']);
        Route::get('/{id}', [TaxonomyController::class, 'show'])->whereUuid('id');
        Route::patch('/{id}', [TaxonomyController::class, 'update'])->whereUuid('id');
        Route::delete('/{id}', [TaxonomyController::class, 'destroy'])->whereUuid('id');
    });
