<?php

use App\Http\Controllers\Api\OfficePositionsController;
use Illuminate\Support\Facades\Route;

// 2026-12-27: the office's positions and sign-off chain. Loaded by one line at the end of api.php (require).
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->prefix('office/positions')->group(function () {
    Route::get('/', [OfficePositionsController::class, 'show'])->middleware('can:clients.view')->name('api.office.positions');
    Route::put('/', [OfficePositionsController::class, 'update'])->middleware('can:users.manage')->name('api.office.positions.update');
});
