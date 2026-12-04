<?php

use App\Http\Middleware\AuthJsonResponse;
use App\Http\Middleware\RequireActiveIdentity;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\EmailVerificationNotificationController;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;
use Laravel\Fortify\Http\Controllers\VerifyEmailController;

Route::middleware(AuthJsonResponse::class)->group(function (): void {
    Route::post('/register', [RegisteredUserController::class, 'store'])
        ->middleware(['guest:web', 'throttle:biophlo-registration'])
        ->name('register.store');
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware(['guest:web', 'throttle:biophlo-login'])
        ->name('login.store');
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:web')
        ->name('logout');

    Route::middleware([RequireActiveIdentity::class, 'throttle:biophlo-verification'])->group(function (): void {
        Route::get('/email/verify/{id}/{hash}', VerifyEmailController::class)
            ->whereUuid('id')
            ->middleware('signed:relative')
            ->name('verification.verify');
        Route::post('/email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
            ->name('verification.send');
    });
});
