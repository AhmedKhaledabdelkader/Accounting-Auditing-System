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
    // 2026-12-25: the client's own portal (React): their company's documents only, whatever the id.
    Route::prefix('portal')->middleware('can:portal.use')->controller(\App\Http\Controllers\Api\PortalController::class)->group(function () {
        Route::get('/', 'show')->name('api.portal.show');
        Route::post('requests/{id}/files', 'upload')->whereNumber('id')->name('api.portal.requests.upload');
        Route::put('requests/{id}/declare', 'declare')->whereNumber('id')->name('api.portal.requests.declare');
        Route::get('requests/{id}/letter', 'letter')->whereNumber('id')->name('api.portal.requests.letter');
        Route::get('files/{id}', 'download')->whereNumber('id')->name('api.portal.files.download');
        Route::delete('files/{id}', 'destroyFile')->whereNumber('id')->name('api.portal.files.destroy');
        Route::post('archive', 'archive')->name('api.portal.archive');
        Route::get('messages', 'messages')->name('api.portal.messages');
        Route::post('messages', 'send')->name('api.portal.messages.send');
    });
    // 2026-12-24: the dashboard of the system's owner (the platform's office only): the accounting offices and their owners.
    Route::prefix('platform')->middleware('can:offices.manage')->controller(\App\Http\Controllers\Api\PlatformController::class)->group(function () {
        Route::get('overview', 'overview')->name('api.platform.overview');
        Route::post('offices', 'store')->middleware('once')->name('api.platform.offices.store');
        Route::put('offices/{id}', 'update')->whereNumber('id')->middleware('once')->name('api.platform.offices.update');
        Route::put('offices/{id}/owners/{user}/password', 'ownerPassword')->whereNumber(['id', 'user'])->name('api.platform.owners.password');
    });
    // The classification tree, as the classifier page has it; «apply to the group» (a client's code prefix → a rule).
    Route::get('taxonomy', [\App\Http\Controllers\Api\TaxonomyController::class, 'index'])->middleware('can:classify.view')->name('api.taxonomy');
    Route::post('classification-rules/code-groups', [\App\Http\Controllers\Api\CodeGroupsController::class, 'store'])->middleware('can:classify.correct')->name('api.code-groups.store');
    Route::delete('classification-rules/code-groups/{mark}', [\App\Http\Controllers\Api\CodeGroupsController::class, 'destroy'])->middleware('can:classify.correct')->name('api.code-groups.destroy');
});

// Before signing in (the sign-up page): the roles a new account may ask for. Limited like the sign-in.
Route::get('signup/roles', [\App\Http\Controllers\Api\SignupController::class, 'roles'])->middleware('throttle:api')->name('api.signup.roles');

// 2026-12-09: the first page's «ابدأ تجربتك الآن» (no account). At most 5 requests per 10 minutes per visitor.
Route::post('trial-requests', [\App\Http\Controllers\Api\TrialRequestController::class, 'store'])->middleware('throttle:5,10')->name('api.trial-requests.store');
Route::get('fx-rate', [\App\Http\Controllers\Api\FxRateController::class, 'show'])->middleware(['auth:sanctum', 'active', 'throttle:api'])->name('api.fx-rate');
require base_path('routes/apis/confirmations.php');
require base_path('routes/apis/positions.php');
require base_path('routes/apis/support.php');
require base_path('routes/apis/analytical.php');
require base_path('routes/apis/mci.php');
require base_path('routes/apis/report-documents.php');
require base_path('routes/apis/office-templates.php');
require base_path('routes/apis/request-tracking.php');
require base_path('routes/apis/document-reads.php');
require base_path('routes/apis/ai-review-run.php');
