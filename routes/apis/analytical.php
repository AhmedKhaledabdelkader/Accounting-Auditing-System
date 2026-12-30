<?php

use App\Http\Controllers\Api\AnalyticalReviewController;
use Illuminate\Support\Facades\Route;

// 2026-12-27: the analytical procedures (ISA 520), planning and completion. Loaded from api.php (require).
Route::middleware(['auth:sanctum', 'active', 'throttle:api', 'file.open'])->prefix('clients')->group(function () {
    Route::get('/{id}/analytical', [AnalyticalReviewController::class, 'show'])->middleware('can:clients.view')->name('api.clients.analytical');
    Route::put('/{id}/analytical/{stage}', [AnalyticalReviewController::class, 'save'])->middleware('can:clients.manage')->name('api.clients.analytical.save');
});

// The AI suggestions (phase 2) go through the AI budget of the office (ai.payer).
Route::middleware(['auth:sanctum', 'active', 'ai.payer', 'throttle:api'])->prefix('clients')->group(function () {
    Route::post('/{id}/analytical/suggest', [AnalyticalReviewController::class, 'suggest'])->middleware(['can:clients.manage', 'throttle:20,10'])->name('api.clients.analytical.suggest');
});
