<?php

use App\Http\Controllers\BadgeWalletController;
use App\Http\Controllers\CommunicationsController;
use App\Http\Controllers\DataOperationsController;
use App\Http\Controllers\LearningAccessController;
use App\Http\Controllers\LearningRuntimeController;
use App\Http\Controllers\PlatformIdentityController;
use App\Http\Controllers\SiteFeaturesController;
use App\Http\Middleware\AuthJsonResponse;
use App\Http\Middleware\RequireActiveIdentity;
use App\Services\MailOutbox;
use App\Services\Reporting;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;

$verified = [AuthJsonResponse::class, RequireActiveIdentity::class.':verified'];

Route::middleware($verified)->group(function (): void {
    Route::match(['get', 'patch'], '/me/profile', [PlatformIdentityController::class, 'profile']);
    Route::match(['get', 'patch'], '/me/preferences', [PlatformIdentityController::class, 'preferences']);
    Route::post('/me/staff-invitation', [PlatformIdentityController::class, 'acceptInvite'])->middleware('throttle:5,1');
    Route::get('/me/courses/{id?}', [LearningAccessController::class, 'courses'])->whereUuid('id');
    Route::get('/me/courses/{id}/modules', [LearningAccessController::class, 'modules'])->whereUuid('id');
    Route::get('/admin/{kind}/{id?}', [PlatformIdentityController::class, 'directory'])
        ->whereIn('kind', ['users', 'students', 'instructors'])->whereUuid('id')->can('view-user-directory');
    Route::get('/admin/security/audit', [PlatformIdentityController::class, 'audit'])->can('view-security-audit');
    Route::middleware('can:operate-accounts')->group(function (): void {
        Route::post('/admin/security/reauthenticate', [PlatformIdentityController::class, 'stepUp'])->middleware('throttle:biophlo-mfa');
        Route::patch('/admin/users/{id}/{operation}', [PlatformIdentityController::class, 'operate'])
            ->whereUuid('id')->whereIn('operation', ['status', 'roles', 'revoke-sessions']);
        Route::post('/admin/invitations', [PlatformIdentityController::class, 'invite']);
        Route::delete('/admin/invitations/{id}', [PlatformIdentityController::class, 'revokeInvite'])->whereUuid('id');
    });
    Route::middleware('can:manage-enrollments')->group(function (): void {
        Route::get('/admin/enrollments', [LearningAccessController::class, 'adminIndex']);
        Route::post('/admin/enrollments', [LearningAccessController::class, 'grant']);
        Route::post('/admin/enrollments/{id}/revoke', [LearningAccessController::class, 'revoke'])->whereUuid('id');
    });
    Route::put('/admin/courses/{id}/preview', [LearningAccessController::class, 'configurePreview'])->whereUuid('id')->can('publish-course', 'id');
    Route::post('/learning/launches', [LearningRuntimeController::class, 'launch'])->middleware('throttle:12,1');
    Route::get('/me/badges/{id?}', [BadgeWalletController::class, 'wallet'])->whereUuid('id');
    Route::get('/me/badges/{id}/artwork', [BadgeWalletController::class, 'artwork'])->whereUuid('id')->name('learner.badge.artwork');
    Route::get('/me/rewards', [BadgeWalletController::class, 'rewards']);
    Route::get('/me/reward-redemptions', [BadgeWalletController::class, 'redemptions']);
    Route::get('/me/reward-redemptions/{id}/download', [BadgeWalletController::class, 'downloadReward'])->whereUuid('id');
    Route::post('/me/rewards/{id}/redeem', [BadgeWalletController::class, 'redeem'])->whereUuid('id');
    Route::get('/admin/student-badges', [BadgeWalletController::class, 'records'])->can('award-badges');
    Route::post('/admin/student-badges/{id}/revoke', [BadgeWalletController::class, 'revoke'])->whereUuid('id')->can('award-badges');
    Route::get('/me/{type}', [LearningRuntimeController::class, 'learnerReports'])->whereIn('type', ['dashboard', 'activity', 'progress', 'attempts']);
    Route::get('/admin/{type}', [LearningRuntimeController::class, 'adminReports'])->whereIn('type', ['student-progress', 'attempts']);
    Route::middleware('can:manage-runtime')->controller(LearningRuntimeController::class)->group(function (): void {
        Route::get('/admin/packages', 'packages');
        Route::post('/admin/packages', 'upload')->middleware('throttle:8,1');
        Route::post('/admin/packages/{id}/publish', 'select')->whereUuid('id');
        Route::post('/admin/packages/{id}/retry', 'retryImport')->whereUuid('id');
        Route::get('/admin/runtime/diagnostics', 'diagnostics');
        Route::post('/admin/runtime/attempts/{id}/reconcile', 'retryAttempt')->whereUuid('id');
    });
    Route::get('/me/saved', [SiteFeaturesController::class, 'saved']);
    Route::match(['put', 'delete'], '/me/saved/{kind}/{id}', [SiteFeaturesController::class, 'saved'])
        ->whereIn('kind', ['courses', 'resources', 'past-papers', 'videos'])->whereUuid('id');
    Route::middleware('can:manage-site-settings')->controller(SiteFeaturesController::class)->group(function (): void {
        Route::match(['get', 'patch'], '/admin/settings/{section}', 'settings')->whereIn('section', ['site', 'general']);
        Route::match(['get', 'put'], '/admin/content-translations', 'translations');
        Route::get('/admin/contact-inquiries/{id?}', 'adminInquiries')->whereUuid('id');
        Route::patch('/admin/contact-inquiries/{id}', 'adminInquiries')->whereUuid('id');
    });
    Route::middleware('can:manage-content')->controller(SiteFeaturesController::class)->group(function (): void {
        Route::match(['get', 'post'], '/admin/{kind}', 'adminEntries')->whereIn('kind', ['videos', 'faqs', 'testimonials']);
        Route::match(['get', 'put', 'delete'], '/admin/{kind}/{id}', 'adminEntries')->whereIn('kind', ['videos', 'faqs', 'testimonials'])->whereUuid('id');
        Route::post('/admin/{kind}/{id}/publish', 'publish')->whereIn('kind', ['videos', 'faqs', 'testimonials'])->whereUuid('id');
    });
    Route::controller(CommunicationsController::class)->group(function (): void {
        Route::get('/{channel}', 'index')->whereIn('channel', ['questions', 'conversations']);
        Route::post('/{channel}', 'create')->whereIn('channel', ['questions', 'conversations'])->middleware('throttle:20,1');
        Route::prefix('me')->group(function (): void {
            Route::get('/{channel}', 'index')->whereIn('channel', ['tickets', 'questions', 'conversations']);
            Route::post('/{channel}', 'create')->whereIn('channel', ['tickets', 'questions', 'conversations'])->middleware('throttle:20,1');
        });
        Route::match(['get', 'post'], '/{channel}/{id}/{stream}', 'posts')
            ->where(['channel' => 'questions(?=/[^/]+/answers)|conversations(?=/[^/]+/messages)', 'stream' => 'answers|messages'])->whereUuid('id');
        Route::patch('/questions/{id}/answers/{postId}', 'editQuestion')->whereUuid(['id', 'postId']);
        Route::post('/conversations/{id}/read', 'read')->whereUuid('id');
        Route::match(['get', 'post'], '/me/{channel}/{id}/messages', 'posts')->where('channel', 'tickets')->whereUuid('id');
        Route::get('/me/tickets/{id}/attachments/{postId}', 'ticketFile')->whereUuid(['id', 'postId'])->name('support.attachment');
        Route::post('/admin/{channel}/{id}/moderate', 'moderate')->whereIn('channel', ['questions', 'conversations'])->whereUuid('id')->can('moderate-communications');
        Route::middleware('can:manage-support')->group(function (): void {
            Route::get('/admin/tickets/{id?}', 'adminTickets')->whereUuid('id');
            Route::patch('/admin/tickets/{id}', 'adminTickets')->whereUuid('id');
            Route::match(['get', 'post'], '/admin/{channel}/{id}/messages', 'posts')->where('channel', 'tickets')->whereUuid('id');
        });
    });
    Route::controller(DataOperationsController::class)->group(function (): void {
        Route::post('/events', 'recordEvent')->middleware('throttle:10,1');
        Route::get('/admin/reports/{type}', 'report')->whereIn('type', Reporting::TYPES);
        Route::get('/admin/analytics/{type}', 'report')->whereIn('type', Reporting::TYPES);
        Route::middleware('can:manage-exports')->group(function (): void {
            Route::get('/admin/exports/{id?}', 'exports')->whereUuid('id');
            Route::post('/admin/exports', 'exports')->middleware('throttle:10,1');
            Route::get('/admin/exports/{id}/download', 'download')->whereUuid('id')->middleware('signed:relative')->name('reports.export.download');
        });
        Route::middleware('can:manage-data-operations')->group(function (): void {
            Route::post('/admin/imports/enrollments', 'import')->middleware('throttle:10,1');
            Route::get('/admin/imports/{id?}', 'importHistory')->whereUuid('id');
            Route::match(['get', 'patch'], '/admin/retention/inquiries', 'retention');
            Route::patch('/admin/retention/inquiries/{id}/hold', 'hold')->whereUuid('id');
            Route::post('/admin/retention/inquiries/purge', 'purgeInquiries')->middleware('throttle:5,1');
            Route::get('/admin/retention/inquiries/purge/{id}', 'purgeInquiries')->whereUuid('id');
        });
    });
});

Route::post('/integrations/runtime/events', [LearningRuntimeController::class, 'callback']);
Route::post('/integrations/mail/events', function (Request $request, MailOutbox $mail): Response {
    $mail->receive($request);

    return response()->noContent();
});
Route::get('/{kind}', [SiteFeaturesController::class, 'publicEntries'])->whereIn('kind', ['videos', 'faqs', 'testimonials']);
Route::get('/site/maintenance', [SiteFeaturesController::class, 'maintenance']);
Route::post('/contact-inquiries', [SiteFeaturesController::class, 'inquiry'])->middleware('throttle:5,1');
Route::get('/courses/{slug}/preview', [LearningAccessController::class, 'preview'])->where('slug', '[a-z0-9-]{1,64}');
Route::get('/courses/{slug}/preview/{release}/{asset}', [LearningAccessController::class, 'previewFile'])
    ->where('slug', '[a-z0-9-]{1,64}')->whereUuid(['release', 'asset'])->middleware('signed:relative')->name('learning.preview.file');
