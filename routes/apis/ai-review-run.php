<?php

use App\Http\Controllers\Api\AiReviewRunController;
use Illuminate\Support\Facades\Route;

// 2026-12-29: مراجعة الذكاء الاصطناعي للقوائم في الخلفية (تبدأ، والصفحة تسأل عن حالتها). Loaded from api.php (require).
Route::middleware(['auth:sanctum', 'active', 'ai.payer', 'throttle:api'])->prefix('financial-reports')->group(function () {
    Route::post('/{id}/ai-review/start', [AiReviewRunController::class, 'start'])->middleware(['can:reports.edit', 'ai.budget'])->name('financial-reports.ai-review.start');
    Route::delete('/{id}/ai-review/run', [AiReviewRunController::class, 'cancel'])->middleware('can:reports.edit')->name('financial-reports.ai-review.cancel');
    Route::get('/{id}/ai-review/status', [AiReviewRunController::class, 'status'])->middleware('can:reports.view')->name('financial-reports.ai-review.status');
});
