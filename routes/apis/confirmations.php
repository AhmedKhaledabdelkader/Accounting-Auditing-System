<?php

use App\Http\Controllers\Api\ConfirmationReplyController;
use App\Http\Controllers\Api\ConfirmationsController;
use App\Http\Controllers\Api\ConfirmationsPortalController;
use Illuminate\Support\Facades\Route;

// 2026-12-26: external confirmations (ISA 505). Loaded by one line at the end of api.php (require), so each group carries
// its own protections here.

// The office's side: the same protections as the other client routes (a closed year is read only).
Route::middleware(['auth:sanctum', 'active', 'ai.payer', 'throttle:api', 'throttle:uploads', 'file.open'])->prefix('clients')->group(function () {
    Route::get('/{id}/confirmations', [ConfirmationsController::class, 'index'])->middleware('can:clients.view')->name('api.clients.confirmations');
    Route::post('/{id}/confirmations', [ConfirmationsController::class, 'store'])->middleware('can:clients.manage')->name('api.clients.confirmations.store');
    Route::post('/{id}/confirmations/ledger', [ConfirmationsController::class, 'ledger'])->middleware('can:clients.manage')->name('api.clients.confirmations.ledger');
    Route::post('/{id}/confirmations/send-via-client', [ConfirmationsController::class, 'sendViaClient'])->middleware('can:clients.manage')->name('api.clients.confirmations.send-via-client');
    Route::post('/{id}/confirmations/request-approval', [ConfirmationsController::class, 'requestApproval'])->middleware('can:clients.manage')->name('api.clients.confirmations.request-approval');
    Route::put('/{id}/confirmations/{confirmation}', [ConfirmationsController::class, 'update'])->whereNumber('confirmation')->middleware('can:clients.manage')->name('api.clients.confirmations.update');
    Route::delete('/{id}/confirmations/{confirmation}', [ConfirmationsController::class, 'destroy'])->whereNumber('confirmation')->middleware('can:clients.manage')->name('api.clients.confirmations.destroy');
    Route::post('/{id}/confirmations/{confirmation}/approve', [ConfirmationsController::class, 'approveManually'])->whereNumber('confirmation')->middleware('can:clients.manage')->name('api.clients.confirmations.approve');
    Route::post('/{id}/confirmations/{confirmation}/link', [ConfirmationsController::class, 'makeLink'])->whereNumber('confirmation')->middleware('can:clients.manage')->name('api.clients.confirmations.link');
    Route::post('/{id}/confirmations/{confirmation}/reply', [ConfirmationsController::class, 'uploadReply'])->whereNumber('confirmation')->middleware('can:clients.manage')->name('api.clients.confirmations.reply');
    Route::post('/{id}/confirmations/{confirmation}/read', [ConfirmationsController::class, 'readReply'])->whereNumber('confirmation')->middleware('can:clients.manage')->name('api.clients.confirmations.read');
    Route::get('/{id}/confirmations/{confirmation}/reply', [ConfirmationsController::class, 'downloadReply'])->whereNumber('confirmation')->middleware('can:clients.view')->name('api.clients.confirmations.reply.download');
});

// The client's portal: approving or rejecting the letters; the letters handed to them to send, and the replies they upload.
Route::middleware(['auth:sanctum', 'active', 'ai.payer', 'throttle:api', 'throttle:uploads', 'can:portal.use'])->prefix('portal/confirmations')->controller(ConfirmationsPortalController::class)->group(function () {
    Route::get('/', 'index')->name('api.portal.confirmations');
    Route::post('{id}/approve', 'approve')->whereNumber('id')->name('api.portal.confirmations.approve');
    Route::post('{id}/reject', 'reject')->whereNumber('id')->name('api.portal.confirmations.reject');
    Route::post('{id}/sent', 'sent')->whereNumber('id')->name('api.portal.confirmations.sent');
    Route::post('{id}/reply', 'reply')->whereNumber('id')->name('api.portal.confirmations.reply');
});

// The party's reply through the one-time link (no account). At most 20 requests a minute per visitor.
Route::middleware('throttle:20,1')->prefix('confirm')->controller(ConfirmationReplyController::class)->group(function () {
    Route::get('{token}', 'show')->where('token', '[A-Za-z0-9]{32,80}')->name('api.confirm.show');
    Route::post('{token}', 'reply')->where('token', '[A-Za-z0-9]{32,80}')->name('api.confirm.reply');
});
