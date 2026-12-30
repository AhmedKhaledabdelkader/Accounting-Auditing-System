<?php

use App\Http\Controllers\Api\DocumentReadsController;
use Illuminate\Support\Facades\Route;

// 2026-12-28: the documents of a client year and what the AI read on each. Loaded from api.php (require).
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->prefix('clients')->group(function () {
    Route::get('/{id}/document-reads', [DocumentReadsController::class, 'index'])->middleware('can:clients.view')->name('api.clients.document-reads');
});

// Reading a document now goes through the AI budget of the office (ai.payer).
Route::middleware(['auth:sanctum', 'active', 'ai.payer', 'throttle:api'])->prefix('clients')->group(function () {
    Route::post('/{id}/document-reads/{fileId}/read', [DocumentReadsController::class, 'read'])->middleware(['can:clients.manage', 'throttle:30,10'])->name('api.clients.document-reads.read');
});
