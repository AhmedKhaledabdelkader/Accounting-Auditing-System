<?php

use App\Http\Controllers\Api\RequestTrackingController;
use Illuminate\Support\Facades\Route;

// 2026-12-28: following the documents asked of a client: due dates, how long each waits, and each request's history. Loaded from api.php (require).
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->prefix('clients')->group(function () {
    Route::get('/{id}/requests-tracking', [RequestTrackingController::class, 'show'])->middleware('can:clients.view')->name('api.clients.requests-tracking');
    Route::put('/{id}/requests-tracking', [RequestTrackingController::class, 'due'])->middleware('can:clients.manage')->name('api.clients.requests-tracking.due');
});
