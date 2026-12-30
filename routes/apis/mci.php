<?php

use App\Http\Controllers\Api\MciExportController;
use Illuminate\Support\Facades\Route;

// 2026-12-27: the Ministry of Commerce «قوائم» workbook (MCI iFile) of a version of the statements. Loaded from api.php (require).
Route::middleware(['auth:sanctum', 'active', 'throttle:api', 'file.open'])->prefix('financial-reports')->group(function () {
    Route::get('/{id}/versions/{version}/mci', [MciExportController::class, 'show'])->whereNumber('version')->middleware('can:reports.view')->name('financial-reports.versions.mci');
    Route::get('/{id}/versions/{version}/mci.xlsx', [MciExportController::class, 'download'])->whereNumber('version')->middleware(['can:reports.export', 'throttle:20,10'])->name('financial-reports.versions.mci.xlsx');
    Route::put('/{id}/mci-mapping', [MciExportController::class, 'mapping'])->middleware('can:reports.edit')->name('financial-reports.mci-mapping');
});

// 2026-12-28: the filing on Qawaem as the auditor did it (date, the platform's request number). Outside `file.open`: the
// filing is made after the report is issued, often once the file is closed.
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->prefix('financial-reports')->group(function () {
    Route::put('/{id}/mci-submission', [MciExportController::class, 'submission'])->middleware('can:reports.export')->name('financial-reports.mci-submission');
});
