<?php

use Illuminate\Support\Facades\Route;

// Every endpoint needs an active account (the pages' session, or an API key: Sanctum) and its permission (config/permissions.php).
// Limited (config/security.php): requests a minute per user, and uploads a minute per office (only requests carrying files count).
// A closed client's year is read only (file.open, 2026-12-08: ISA 230).
Route::middleware(['auth:sanctum', 'active', 'ai.payer', 'throttle:api', 'throttle:uploads', 'file.open'])->group(function () {
    // Who is signed in, their office, role and permissions (FE-18): no permission of its own.
    Route::get('me', [\App\Http\Controllers\Api\MeController::class, 'show'])->name('api.me');
    Route::prefix('classify')->group(base_path('routes/apis/classify.php'));
    Route::prefix('classification-cache')->group(base_path('routes/apis/classification-cache.php'));
    Route::prefix('companies')->group(base_path('routes/apis/companies.php'));
    Route::prefix('financial-reports')->group(base_path('routes/apis/financial-reports.php'));
    Route::prefix('statement-synonyms')->group(base_path('routes/apis/statement-synonyms.php'));
    Route::prefix('clients')->group(base_path('routes/apis/clients.php'));
    // Every audit file's status at once (B8: the home page asked one per client).
    Route::get('engagements', [\App\Http\Controllers\Api\EngagementController::class, 'index'])->middleware('can:clients.view')->name('api.engagements.index');
    // 2026-12-07: the audit manager's and the partner's home (the files to review / approve, notes, load, misstatements, risks).
    Route::get('dashboard/{view}', [\App\Http\Controllers\Api\DashboardController::class, 'show'])->where('view', '[a-z]+')->middleware('can:clients.view')->name('api.dashboard');
    // The brief's path: GET /engagements/{client}/status?year=
    Route::get('engagements/{id}/status', [\App\Http\Controllers\Api\EngagementController::class, 'status'])->middleware('can:clients.view')->name('api.engagements.status');
    Route::prefix('account')->group(base_path('routes/apis/account.php'));
    Route::prefix('office')->group(base_path('routes/apis/office.php'));
    // The classification tree, as the classifier page has it; «apply to the group» (a client's code prefix → a rule).
    Route::get('taxonomy', [\App\Http\Controllers\Api\TaxonomyController::class, 'index'])->middleware('can:classify.view')->name('api.taxonomy');
    Route::post('classification-rules/code-groups', [\App\Http\Controllers\Api\CodeGroupsController::class, 'store'])->middleware('can:taxonomy.manage')->name('api.code-groups.store');
    Route::delete('classification-rules/code-groups/{mark}', [\App\Http\Controllers\Api\CodeGroupsController::class, 'destroy'])->middleware('can:taxonomy.manage')->name('api.code-groups.destroy');
});

// Before signing in (the sign-up page): the roles a new account may ask for. Limited like the sign-in.
Route::get('signup/roles', [\App\Http\Controllers\Api\SignupController::class, 'roles'])->middleware('throttle:api')->name('api.signup.roles');

// 2026-12-09: the first page's «ابدأ تجربتك الآن» (no account). At most 5 requests per 10 minutes per visitor.
Route::post('trial-requests', [\App\Http\Controllers\Api\TrialRequestController::class, 'store'])->middleware('throttle:5,10')->name('api.trial-requests.store');
