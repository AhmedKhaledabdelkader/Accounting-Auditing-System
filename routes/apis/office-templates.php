<?php

use App\Http\Controllers\Api\OfficeTemplatesController;
use Illuminate\Support\Facades\Route;

// 2026-12-27: each office's own templates (letters, auditor's report, financial statements) and wording. Loaded from api.php.
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->prefix('office/templates')->group(function () {
    Route::get('/', [OfficeTemplatesController::class, 'index'])->middleware('can:users.manage')->name('api.office.templates');
    Route::put('/texts', [OfficeTemplatesController::class, 'saveText'])->middleware('can:users.manage')->name('api.office.templates.texts');
    Route::get('/{slug}', [OfficeTemplatesController::class, 'download'])->where('slug', '[a-z0-9_.-]+')->middleware('can:users.manage')->name('api.office.templates.download');
    Route::post('/{slug}', [OfficeTemplatesController::class, 'upload'])->where('slug', '[a-z0-9_.-]+')->middleware(['can:users.manage', 'throttle:uploads'])->name('api.office.templates.upload');
    Route::delete('/{slug}', [OfficeTemplatesController::class, 'remove'])->where('slug', '[a-z0-9_.-]+')->middleware('can:users.manage')->name('api.office.templates.remove');
});
