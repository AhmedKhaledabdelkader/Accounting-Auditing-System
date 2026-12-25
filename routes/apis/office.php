<?php

use App\Http\Controllers\Api\OfficeProfileController;
use Illuminate\Support\Facades\Route;

// The signed-in user's office: its own details as its letters and auditor's reports print them (the office's admin).
Route::get('/profile', [OfficeProfileController::class, 'show'])->middleware('can:users.manage')->name('api.office.profile');
Route::put('/profile', [OfficeProfileController::class, 'update'])->middleware('can:users.manage')->name('api.office.profile.update');
// خطة 9/10 (البند 8): the office's extra audit procedures, on top of the program.
Route::get('/procedures', [OfficeProfileController::class, 'procedures'])->middleware('can:users.manage')->name('api.office.procedures');
Route::put('/procedures', [OfficeProfileController::class, 'saveProcedures'])->middleware('can:users.manage')->name('api.office.procedures.save');

// 2026-12-24: the office owner's dashboard: the employees (with their Gmail) and the companies (team, client's login), at once.
Route::get('/overview', [\App\Http\Controllers\Api\OfficeDashboardController::class, 'overview'])->middleware('can:users.manage')->name('api.office.overview');
Route::put('/settings', [\App\Http\Controllers\Api\OfficeDashboardController::class, 'settings'])->middleware('can:users.manage')->name('api.office.settings');
Route::post('/users', [\App\Http\Controllers\Api\OfficeDashboardController::class, 'storeUser'])->middleware('can:users.manage')->middleware('once')->name('api.office.users.store');
Route::put('/users/{id}/password', [\App\Http\Controllers\Api\OfficeDashboardController::class, 'password'])->whereNumber('id')->middleware('can:users.manage')->name('api.office.users.password');
Route::put('/users/{id}/mailbox', [\App\Http\Controllers\Api\OfficeDashboardController::class, 'mailbox'])->whereNumber('id')->middleware('can:users.manage')->middleware('once')->name('api.office.users.mailbox');

// B3 (2026-12-04): the office's users, the invite (office code + sign-up link), the permission table and the change log.
Route::get('/users', [\App\Http\Controllers\Api\AccessController::class, 'users'])->middleware('can:users.manage')->name('api.office.users');
Route::patch('/users/{id}', [\App\Http\Controllers\Api\AccessController::class, 'updateUser'])->whereNumber('id')->middleware('can:users.manage')->middleware('once')->name('api.office.users.update');
Route::get('/invite', [\App\Http\Controllers\Api\AccessController::class, 'invite'])->middleware('can:users.manage')->name('api.office.invite');
Route::get('/roles', [\App\Http\Controllers\Api\AccessController::class, 'roles'])->middleware('can:users.manage')->name('api.office.roles');
Route::put('/roles/{id}', [\App\Http\Controllers\Api\AccessController::class, 'updateRole'])->whereNumber('id')->middleware('can:roles.manage')->middleware('once')->name('api.office.roles.update');
Route::get('/access-log', [\App\Http\Controllers\Api\AccessController::class, 'log'])->middleware('can:users.manage')->name('api.office.access-log');

// 2026-12-09 (features 10 and 2): continuing professional development, the yearly independence declaration, and the
// office's profitability (the partner's only; the controller checks).
Route::get('/cpd', [\App\Http\Controllers\Api\PracticeController::class, 'cpd'])->middleware('can:clients.view')->name('api.office.cpd');
Route::post('/cpd', [\App\Http\Controllers\Api\PracticeController::class, 'storeCpd'])->middleware('can:clients.view')->middleware('once')->name('api.office.cpd.store');
Route::delete('/cpd/{id}', [\App\Http\Controllers\Api\PracticeController::class, 'destroyCpd'])->whereNumber('id')->middleware('can:clients.view')->name('api.office.cpd.destroy');
Route::get('/declarations', [\App\Http\Controllers\Api\PracticeController::class, 'declarations'])->middleware('can:clients.view')->name('api.office.declarations');
Route::post('/declarations', [\App\Http\Controllers\Api\PracticeController::class, 'declare'])->middleware('can:clients.view')->middleware('once')->name('api.office.declarations.store');
Route::get('/profitability', [\App\Http\Controllers\Api\PracticeController::class, 'profitability'])->middleware('can:clients.view')->name('api.office.profitability');
// 2026-12-09 (feature 7): the knowledge library's assistant (on the office's AI provider and budget).
Route::post('/assistant', [\App\Http\Controllers\Api\AssistantController::class, 'ask'])->middleware('can:clients.view')->middleware('ai.budget')->name('api.office.assistant');
// 2026-12-09: the demo requests from the first page (the system admin's; the controller checks).
Route::get('/trial-requests', [\App\Http\Controllers\Api\TrialRequestController::class, 'index'])->middleware('can:users.manage')->name('api.office.trial-requests');
Route::put('/trial-requests/{id}', [\App\Http\Controllers\Api\TrialRequestController::class, 'update'])->whereNumber('id')->middleware('can:users.manage')->name('api.office.trial-requests.update');
