<?php

use App\Http\Controllers\Api\ReportDocumentsController;
use Illuminate\Support\Facades\Route;

// 2026-12-27 (phase 4): the English auditor's report and the representation letter (ISA 580). Loaded from api.php (require).
Route::middleware(['auth:sanctum', 'active', 'throttle:api', 'file.open'])->prefix('clients')->group(function () {
    Route::get('/{id}/report-documents', [ReportDocumentsController::class, 'show'])->middleware('can:clients.view')->name('api.clients.report-documents');
    Route::put('/{id}/report-documents/{doc}', [ReportDocumentsController::class, 'save'])->middleware('can:clients.manage')->name('api.clients.report-documents.save');
    Route::get('/{id}/report-documents/auditor-report-en.docx', [ReportDocumentsController::class, 'reportEn'])->middleware('can:clients.view')->name('api.clients.report-documents.report-en');
    Route::get('/{id}/report-documents/representation.docx', [ReportDocumentsController::class, 'letter'])->middleware('can:clients.view')->name('api.clients.report-documents.letter');
});

// The AI translation goes through the office's AI budget (ai.payer).
Route::middleware(['auth:sanctum', 'active', 'ai.payer', 'throttle:api'])->prefix('clients')->group(function () {
    Route::post('/{id}/report-documents/translate', [ReportDocumentsController::class, 'translate'])->middleware(['can:clients.manage', 'throttle:20,10'])->name('api.clients.report-documents.translate');
});
