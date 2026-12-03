<?php

use App\Http\Controllers\Api\OfficeProfileController;
use Illuminate\Support\Facades\Route;

// The signed-in user's office: its own details as its letters and auditor's reports print them (the office's admin).
Route::get('/profile', [OfficeProfileController::class, 'show'])->middleware('can:users.manage')->name('api.office.profile');
Route::put('/profile', [OfficeProfileController::class, 'update'])->middleware('can:users.manage')->name('api.office.profile.update');
