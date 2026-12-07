<?php

use App\Http\Controllers\AccountRecoveryController;
use App\Http\Controllers\LearnerSessionController;
use App\Http\Controllers\MfaController;
use App\Http\Middleware\AuthJsonResponse;
use App\Http\Middleware\RequireActiveIdentity;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\EmailVerificationNotificationController;

Route::middleware(AuthJsonResponse::class)->group(function (): void {
    Route::post('/register', [LearnerSessionController::class, 'register'])
        ->middleware(['guest:web', 'throttle:biophlo-registration'])
        ->name('register.store');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware(['guest:web', 'throttle:biophlo-login'])
        ->name('login.store');
    Route::post('/logout', [LearnerSessionController::class, 'logout'])
        ->middleware('auth:web')
        ->name('logout');

    Route::middleware(['guest:web', 'throttle:biophlo-recovery'])->group(function (): void {
        Route::post('/forgot-password', [AccountRecoveryController::class, 'forgot']);
        Route::post('/reset-password', [AccountRecoveryController::class, 'reset']);
    });
    Route::prefix('mfa')->middleware('throttle:biophlo-mfa')->controller(MfaController::class)->group(function (): void {
        Route::post('/setup', 'setup');
        Route::post('/confirm', 'confirm');
        Route::post('/challenge', 'challenge');
        Route::post('/recovery-codes', 'rotateRecovery');
        Route::delete('/', 'disable');
    });

    Route::middleware([RequireActiveIdentity::class, 'throttle:biophlo-verification'])->group(function (): void {
        Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
            ->name('verification.send');
    });
});

Route::get('/email/verify/{id}/{hash}', [AccountRecoveryController::class, 'verify'])
    ->whereUuid('id')
    ->middleware([RequireActiveIdentity::class, 'throttle:biophlo-verification', 'signed:relative'])
    ->name('verification.verify');
