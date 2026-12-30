<?php

use App\Http\Controllers\Api\SupportTicketController;
use Illuminate\Support\Facades\Route;

// 2026-12-27: the in-app support tickets (the «مساعدة» button) and the support team's inbox. Loaded from api.php (require).
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->prefix('support')->controller(SupportTicketController::class)->group(function () {
    Route::get('tickets', 'mine')->name('api.support.mine');
    Route::post('tickets', 'store')->middleware('throttle:10,10')->name('api.support.store');
    Route::get('unread', 'unread')->name('api.support.unread');
    Route::get('inbox', 'inbox')->name('api.support.inbox');
    Route::get('tickets/{id}', 'show')->whereNumber('id')->name('api.support.show');
    Route::post('tickets/{id}/reply', 'reply')->whereNumber('id')->middleware('throttle:30,10')->name('api.support.reply');
    Route::put('tickets/{id}', 'update')->whereNumber('id')->name('api.support.update');
    Route::get('tickets/{id}/files/{message}/{index}', 'file')->whereNumber(['id', 'message', 'index'])->name('api.support.file');
});
