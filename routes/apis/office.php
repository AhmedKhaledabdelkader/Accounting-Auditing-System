<?php

use App\Http\Controllers\Api\OfficeProfileController;
use Illuminate\Support\Facades\Route;

// The signed-in user's office: its own details as its letters and auditor's reports print them (the office's admin).
Route::get('/profile', [OfficeProfileController::class, 'show'])->middleware('can:users.manage')->name('api.office.profile');
Route::put('/profile', [OfficeProfileController::class, 'update'])->middleware('can:users.manage')->name('api.office.profile.update');

// B3 (2026-12-04): the office's users, the invite (office code + sign-up link), the permission table and the change log.
Route::get('/users', [\App\Http\Controllers\Api\AccessController::class, 'users'])->middleware('can:users.manage')->name('api.office.users');
Route::patch('/users/{id}', [\App\Http\Controllers\Api\AccessController::class, 'updateUser'])->whereNumber('id')->middleware('can:users.manage')->middleware('once')->name('api.office.users.update');
Route::get('/invite', [\App\Http\Controllers\Api\AccessController::class, 'invite'])->middleware('can:users.manage')->name('api.office.invite');
Route::get('/roles', [\App\Http\Controllers\Api\AccessController::class, 'roles'])->middleware('can:users.manage')->name('api.office.roles');
Route::put('/roles/{id}', [\App\Http\Controllers\Api\AccessController::class, 'updateRole'])->whereNumber('id')->middleware('can:roles.manage')->middleware('once')->name('api.office.roles.update');
Route::get('/access-log', [\App\Http\Controllers\Api\AccessController::class, 'log'])->middleware('can:users.manage')->name('api.office.access-log');
