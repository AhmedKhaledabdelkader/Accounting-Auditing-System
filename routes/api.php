<?php

use Illuminate\Support\Facades\Route;

// Every endpoint needs an active account (the pages' session, or an API key: Sanctum) and its permission (config/permissions.php).
// Limited (config/security.php): requests a minute per user, and uploads a minute per office (only requests carrying files count).
Route::middleware(['auth:sanctum', 'active', 'ai.payer', 'throttle:api', 'throttle:uploads'])->group(function () {
    // Who is signed in, their office, role and permissions (FE-18): no permission of its own.
    Route::get('me', [\App\Http\Controllers\Api\MeController::class, 'show'])->name('api.me');
    Route::prefix('classify')->group(base_path('routes/apis/classify.php'));
    Route::prefix('classification-cache')->group(base_path('routes/apis/classification-cache.php'));
    Route::prefix('companies')->group(base_path('routes/apis/companies.php'));
    Route::prefix('financial-reports')->group(base_path('routes/apis/financial-reports.php'));
    Route::prefix('statement-synonyms')->group(base_path('routes/apis/statement-synonyms.php'));
    Route::prefix('clients')->group(base_path('routes/apis/clients.php'));
    // The brief's path: GET /engagements/{client}/status?year=
    Route::get('engagements/{id}/status', [\App\Http\Controllers\Api\EngagementController::class, 'status'])->middleware('can:clients.view')->name('api.engagements.status');
    Route::prefix('account')->group(base_path('routes/apis/account.php'));
    Route::prefix('office')->group(base_path('routes/apis/office.php'));
});
