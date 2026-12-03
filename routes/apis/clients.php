<?php

use App\Http\Controllers\Api\AdjustmentsController;
use App\Http\Controllers\Api\ClientFollowUpController;
use App\Http\Controllers\Api\CompletionController;
use App\Http\Controllers\Api\EngagementController;
use App\Http\Controllers\Api\FindingsController;
use App\Http\Controllers\Api\LettersController;
use App\Http\Controllers\Api\MaterialityController;
use App\Http\Controllers\Api\PreparedPaperController;
use App\Http\Controllers\Api\ProceduresController;
use App\Http\Controllers\Api\RequestsController;
use App\Http\Controllers\Api\RisksController;
use App\Http\Controllers\Api\SamplingController;
use Illuminate\Support\Facades\Route;

// A client's follow-up by email (what is missing, the AI's draft, sending, replies) and the working papers the AI prepares.
Route::get('/{id}/follow-up', [ClientFollowUpController::class, 'show'])->middleware('can:clients.view')->name('api.clients.follow-up');
Route::post('/{id}/follow-up/draft', [ClientFollowUpController::class, 'draft'])->middleware('can:clients.manage')->middleware('ai.budget')->name('api.clients.follow-up.draft');
Route::post('/{id}/follow-up/send', [ClientFollowUpController::class, 'send'])->middleware('can:clients.manage')->name('api.clients.follow-up.send');
Route::post('/{id}/follow-up/replies', [ClientFollowUpController::class, 'reply'])->middleware('can:clients.manage')->middleware('ai.budget')->name('api.clients.follow-up.reply');
Route::get('/{id}/prepared-papers', [PreparedPaperController::class, 'index'])->middleware('can:clients.view')->name('api.clients.papers');
Route::post('/{id}/prepared-papers', [PreparedPaperController::class, 'prepare'])->middleware('can:clients.manage')->middleware('ai.budget')->middleware('once')->name('api.clients.papers.prepare');
// The audit findings: the documents and the recalculations matched with the trial balance, and the accountant's word on each.
Route::get('/{id}/findings', [FindingsController::class, 'index'])->middleware('can:clients.view')->name('api.clients.findings');
Route::get('/{id}/findings/export', [FindingsController::class, 'export'])->middleware('can:clients.view')->name('api.clients.findings.export');
Route::put('/{id}/findings/{key}', [FindingsController::class, 'decide'])->middleware('can:clients.manage')->where('key', '[A-Za-z0-9_-]+')->name('api.clients.findings.decide');
Route::get('/{id}/prepared-papers/{paper}/download', [PreparedPaperController::class, 'download'])->middleware('can:clients.view')->name('api.clients.papers.download');

// The engagement file: the steps' statuses, sign-offs and locks, the blockers, the current phase and the next step; a
// step's sign-offs and the reviewer's notes.
Route::get('/{id}/engagement', [EngagementController::class, 'status'])->middleware('can:clients.view')->name('api.clients.engagement');
Route::post('/{id}/engagement/steps/{step}/sign', [EngagementController::class, 'sign'])->where('step', '[a-z_]+')->middleware('can:clients.manage')->middleware('once')->name('api.clients.engagement.sign');
Route::post('/{id}/engagement/steps/{step}/notes', [EngagementController::class, 'addNote'])->where('step', '[a-z_]+')->middleware('can:clients.manage')->name('api.clients.notes.store');
Route::get('/{id}/review-notes', [EngagementController::class, 'notes'])->middleware('can:clients.view')->name('api.clients.notes');
Route::post('/{id}/review-notes/{note}/{action}', [EngagementController::class, 'act'])->whereNumber('note')->where('action', 'answer|close|reopen')->middleware('can:clients.manage')->name('api.clients.notes.act');

// The engagement file's steps, the same as the pages: risks (5), materiality (6), the audit program (7), the samples (13),
// the adjusting entries and the misstatements (10), the completion memo (16), the release and the auditor's report (17).
Route::get('/{id}/risks', [RisksController::class, 'index'])->middleware('can:clients.view')->name('api.clients.risks');
Route::post('/{id}/risks', [RisksController::class, 'store'])->middleware('can:clients.manage')->name('api.clients.risks.store');
Route::post('/{id}/risks/suggest', [RisksController::class, 'suggest'])->middleware('can:clients.manage')->name('api.clients.risks.suggest');
Route::put('/{id}/risks/{risk}', [RisksController::class, 'update'])->whereNumber('risk')->middleware('can:clients.manage')->name('api.clients.risks.update');
Route::delete('/{id}/risks/{risk}', [RisksController::class, 'destroy'])->whereNumber('risk')->middleware('can:clients.manage')->name('api.clients.risks.destroy');

Route::get('/{id}/materiality', [MaterialityController::class, 'show'])->middleware('can:clients.view')->name('api.clients.materiality');
Route::put('/{id}/materiality', [MaterialityController::class, 'save'])->middleware('can:clients.manage')->name('api.clients.materiality.save');
Route::post('/{id}/materiality/approve', [MaterialityController::class, 'approve'])->middleware('can:clients.manage')->middleware('once')->name('api.clients.materiality.approve');

Route::get('/{id}/procedures', [ProceduresController::class, 'show'])->middleware('can:clients.view')->name('api.clients.procedures');
Route::get('/{id}/procedures/export', [ProceduresController::class, 'export'])->middleware('can:clients.view')->name('api.clients.procedures.export');
Route::put('/{id}/procedures/{area}', [ProceduresController::class, 'save'])->where('area', '[a-z_]+')->middleware('can:clients.manage')->name('api.clients.procedures.save');
Route::post('/{id}/procedures/{area}/procedures', [ProceduresController::class, 'add'])->where('area', '[a-z_]+')->middleware('can:clients.manage')->name('api.clients.procedures.add');
Route::delete('/{id}/procedures/{area}/procedures/{procedure}', [ProceduresController::class, 'destroy'])->where('area', '[a-z_]+')->where('procedure', '[A-Za-z0-9_.-]+')->middleware('can:clients.manage')->name('api.clients.procedures.destroy');
Route::post('/{id}/procedures/{area}/sign', [ProceduresController::class, 'sign'])->where('area', '[a-z_]+')->middleware('can:clients.manage')->middleware('once')->name('api.clients.procedures.sign');

Route::get('/{id}/sampling', [SamplingController::class, 'show'])->middleware('can:clients.view')->name('api.clients.sampling');
Route::post('/{id}/sampling/sales', [SamplingController::class, 'sales'])->middleware(['can:clients.manage', 'ai.budget'])->name('api.clients.sampling.sales');
Route::post('/{id}/sampling/samples', [SamplingController::class, 'draw'])->middleware('can:clients.manage')->middleware('once')->name('api.clients.sampling.draw');
Route::put('/{id}/sampling/samples/{sample}/results', [SamplingController::class, 'results'])->where('sample', 's[0-9]+')->middleware('can:clients.manage')->name('api.clients.sampling.results');
Route::delete('/{id}/sampling/samples/{sample}', [SamplingController::class, 'destroy'])->where('sample', 's[0-9]+')->middleware('can:clients.manage')->name('api.clients.sampling.destroy');
Route::get('/{id}/sampling/samples/{sample}/export', [SamplingController::class, 'export'])->where('sample', 's[0-9]+')->middleware('can:clients.view')->name('api.clients.sampling.export');

Route::get('/{id}/adjustments', [AdjustmentsController::class, 'show'])->middleware('can:clients.view')->name('api.clients.adjustments');
Route::post('/{id}/adjustments/entries', [AdjustmentsController::class, 'store'])->middleware('can:clients.manage')->name('api.clients.entries.store');
Route::post('/{id}/adjustments/entries/import', [AdjustmentsController::class, 'import'])->middleware('can:clients.manage')->name('api.clients.entries.import');
Route::post('/{id}/adjustments/entries/{entry}/move', [AdjustmentsController::class, 'move'])->whereNumber('entry')->middleware('can:clients.manage')->name('api.clients.entries.move');
Route::post('/{id}/misstatements', [AdjustmentsController::class, 'storeMisstatement'])->middleware('can:clients.manage')->name('api.clients.misstatements.store');
Route::put('/{id}/misstatements/{misstatement}', [AdjustmentsController::class, 'updateMisstatement'])->whereNumber('misstatement')->middleware('can:clients.manage')->name('api.clients.misstatements.update');
Route::delete('/{id}/misstatements/{misstatement}', [AdjustmentsController::class, 'destroyMisstatement'])->whereNumber('misstatement')->middleware('can:clients.manage')->name('api.clients.misstatements.destroy');

Route::get('/{id}/completion', [CompletionController::class, 'show'])->middleware('can:clients.view')->name('api.clients.completion');
Route::put('/{id}/completion', [CompletionController::class, 'save'])->middleware('can:clients.manage')->name('api.clients.completion.save');
Route::get('/{id}/release', [CompletionController::class, 'release'])->middleware('can:clients.view')->name('api.clients.release');
Route::put('/{id}/release', [CompletionController::class, 'saveRelease'])->middleware('can:clients.manage')->name('api.clients.release.save');
Route::post('/{id}/release/issue', [CompletionController::class, 'issue'])->middleware('can:clients.manage')->middleware('once')->name('api.clients.release.issue');
Route::get('/{id}/release/report', [CompletionController::class, 'report'])->middleware('can:clients.view')->name('api.clients.release.report');

// The office's statutory letters filled for the client's year (2026-12-03): the catalogue, one as Word, all as a ZIP, a request's.
Route::get('/{id}/letters', [LettersController::class, 'index'])->middleware('can:clients.view')->name('api.clients.letters');
Route::get('/{id}/letters/download', [LettersController::class, 'zip'])->middleware('can:clients.view')->name('api.clients.letters.zip');
Route::get('/{id}/letters/{letter}/download', [LettersController::class, 'download'])->where('letter', '[a-z0-9_]+')->middleware('can:clients.view')->name('api.clients.letters.download');
Route::get('/{id}/requests/{request}/letter', [LettersController::class, 'requestLetter'])->whereNumber('request')->middleware('can:clients.view')->name('api.clients.requests.letter');

// What the office asks the client for (BK-12): a year's requests and their files, the audit checklist, the office's own
// requests, the review, uploads (counted in the office's upload limit), downloads and deletions.
Route::get('/{id}/requests', [RequestsController::class, 'index'])->middleware('can:clients.view')->name('api.clients.requests');
Route::post('/{id}/requests', [RequestsController::class, 'store'])->middleware('can:clients.manage')->name('api.clients.requests.store');
Route::post('/{id}/requests/checklist', [RequestsController::class, 'checklist'])->middleware('can:clients.manage')->middleware('once')->name('api.clients.requests.checklist');
Route::put('/{id}/requests/{request}', [RequestsController::class, 'review'])->whereNumber('request')->middleware('can:clients.manage')->name('api.clients.requests.review');
Route::delete('/{id}/requests/{request}', [RequestsController::class, 'destroy'])->whereNumber('request')->middleware('can:clients.manage')->name('api.clients.requests.destroy');
Route::post('/{id}/requests/{request}/files', [RequestsController::class, 'upload'])->whereNumber('request')->middleware('can:clients.manage')->name('api.clients.requests.upload');
Route::get('/{id}/files/{file}/download', [RequestsController::class, 'download'])->whereNumber('file')->middleware('can:clients.view')->name('api.clients.files.download');
Route::delete('/{id}/files/{file}', [RequestsController::class, 'destroyFile'])->whereNumber('file')->middleware('can:clients.manage')->name('api.clients.files.destroy');

// The audit program under the name the pages' client calls it (BK-12): the same as /procedures.
Route::get('/{id}/program', [ProceduresController::class, 'show'])->middleware('can:clients.view')->name('api.clients.program');
