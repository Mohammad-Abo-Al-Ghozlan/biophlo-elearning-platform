<?php

use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\TaxonomyController;
use App\Http\Middleware\RequireTaxonomyManager;
use Illuminate\Support\Facades\Route;

Route::get('/health/ready', ReadinessController::class)->name('health.readiness');
Route::get('/taxonomies', [TaxonomyController::class, 'index']);

Route::prefix('admin/taxonomies/{type}')
    ->middleware(RequireTaxonomyManager::class)
    ->group(function (): void {
        Route::get('/', [TaxonomyController::class, 'adminIndex']);
        Route::post('/', [TaxonomyController::class, 'store']);
        Route::get('/{id}', [TaxonomyController::class, 'show'])->whereUuid('id');
        Route::patch('/{id}', [TaxonomyController::class, 'update'])->whereUuid('id');
        Route::delete('/{id}', [TaxonomyController::class, 'destroy'])->whereUuid('id');
    });
