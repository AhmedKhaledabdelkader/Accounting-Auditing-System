<?php

use App\Http\Controllers\Api\AdjustmentsController;
use App\Http\Controllers\Api\ClientFollowUpController;
use App\Http\Controllers\Api\ClientsController;
use App\Http\Controllers\Api\CompletionController;
use App\Http\Controllers\Api\EngagementController;
use App\Http\Controllers\Api\FindingsController;
use App\Http\Controllers\Api\LettersController;
use App\Http\Controllers\Api\MaterialityController;
use App\Http\Controllers\Api\PreparedPaperController;
use App\Http\Controllers\Api\RecalculationsController;
use App\Http\Controllers\Api\ProceduresController;
use App\Http\Controllers\Api\RequestsController;
use App\Http\Controllers\Api\RisksController;
use App\Http\Controllers\Api\SamplingController;
use Illuminate\Support\Facades\Route;

// The client portal (the React front end read these from the pages' HTML before, 2026-12-04): the office's clients with
// what waits on each, a client's workspace, the client's portal login, the compressed files sent for them, the general chat,
// the client's files that can serve a purpose, and deleting a client for good (its own permission, as the page).
Route::get('/', [ClientsController::class, 'index'])->middleware('can:clients.view')->name('api.clients.index');
// B3: the file's team (who prepares, reviews and approves it).
Route::get('/{id}/team', [\App\Http\Controllers\Api\AccessController::class, 'team'])->middleware('can:clients.view')->name('api.clients.team');
Route::put('/{id}/team', [\App\Http\Controllers\Api\AccessController::class, 'updateTeam'])->middleware('can:clients.team')->middleware('once')->name('api.clients.team.update');
Route::get('/{id}', [ClientsController::class, 'show'])->middleware('can:clients.view')->name('api.clients.show');
Route::delete('/{id}', [ClientsController::class, 'destroy'])->middleware('can:clients.delete')->middleware('once')->name('api.clients.destroy');
Route::put('/{id}/access', [ClientsController::class, 'access'])->middleware('can:clients.manage')->middleware('once')->name('api.clients.access');
Route::get('/{id}/archives', [ClientsController::class, 'archives'])->middleware('can:clients.view')->name('api.clients.archives');
Route::post('/{id}/archives', [ClientsController::class, 'storeArchive'])->middleware('can:clients.manage')->middleware('ai.budget')->name('api.clients.archives.store');
Route::get('/{id}/messages', [ClientsController::class, 'messages'])->middleware('can:clients.view')->name('api.clients.messages');
Route::post('/{id}/messages', [ClientsController::class, 'sendMessage'])->middleware('can:clients.manage')->name('api.clients.messages.send');
Route::get('/{id}/files', [ClientsController::class, 'files'])->middleware('can:clients.view')->name('api.clients.files');

// A client's follow-up by email (what is missing, the AI's draft, sending, replies) and the working papers the AI prepares.
Route::get('/{id}/follow-up', [ClientFollowUpController::class, 'show'])->middleware('can:clients.view')->name('api.clients.follow-up');
Route::post('/{id}/follow-up/draft', [ClientFollowUpController::class, 'draft'])->middleware('can:clients.manage')->middleware('ai.budget')->name('api.clients.follow-up.draft');
Route::post('/{id}/follow-up/send', [ClientFollowUpController::class, 'send'])->middleware('can:clients.manage')->name('api.clients.follow-up.send');
Route::post('/{id}/follow-up/replies', [ClientFollowUpController::class, 'reply'])->middleware('can:clients.manage')->middleware('ai.budget')->name('api.clients.follow-up.reply');
Route::get('/{id}/prepared-papers', [PreparedPaperController::class, 'index'])->middleware('can:clients.view')->name('api.clients.papers');
Route::post('/{id}/prepared-papers', [PreparedPaperController::class, 'prepare'])->middleware('can:clients.manage')->middleware('ai.budget')->middleware('once')->name('api.clients.papers.prepare');
// «إعادة الاحتساب» in the client's requests: each recalculation explained with the requests it is prepared from (RecalcGuide).
Route::get('/{id}/recalculations', [RecalculationsController::class, 'index'])->middleware('can:clients.view')->name('api.clients.recalculations');
Route::get('/{id}/recalculations/{key}', [RecalculationsController::class, 'show'])->where('key', '[a-z_]+')->middleware('can:clients.view')->name('api.clients.recalculations.show');
Route::post('/{id}/recalculations/{key}/requests', [RecalculationsController::class, 'addRequests'])->where('key', '[a-z_]+')->middleware('can:clients.manage')->middleware('once')->name('api.clients.recalculations.requests');
// The audit findings: the documents and the recalculations matched with the trial balance, and the accountant's word on each.
Route::get('/{id}/findings', [FindingsController::class, 'index'])->middleware('can:clients.view')->name('api.clients.findings');
Route::get('/{id}/findings/export', [FindingsController::class, 'export'])->middleware('can:clients.view')->name('api.clients.findings.export');
Route::put('/{id}/findings/{key}', [FindingsController::class, 'decide'])->middleware('can:clients.manage')->where('key', '[A-Za-z0-9_-]+')->name('api.clients.findings.decide');
Route::put('/{id}/prepared-papers/{kind}/{key}/not-applicable', [PreparedPaperController::class, 'notApplicable'])->whereIn('kind', ['paper', 'recalc'])->where('key', '[a-z_-]+')->middleware('can:clients.manage')->name('api.clients.papers.not-applicable');
Route::get('/{id}/prepared-papers/{paper}/download', [PreparedPaperController::class, 'download'])->middleware('can:clients.view')->name('api.clients.papers.download');

// The engagement file: the steps' statuses, sign-offs and locks, the blockers, the current phase and the next step; a
// step's sign-offs and the reviewer's notes.
Route::get('/{id}/engagement', [EngagementController::class, 'status'])->middleware('can:clients.view')->name('api.clients.engagement');
Route::post('/{id}/engagement/steps/{step}/sign', [EngagementController::class, 'sign'])->where('step', '[a-z_]+')->middleware('can:clients.manage')->middleware('once')->name('api.clients.engagement.sign');
Route::post('/{id}/engagement/steps/{step}/continue', [EngagementController::class, 'continuePast'])->where('step', '[a-z_]+')->middleware('can:clients.manage')->middleware('once')->name('api.clients.engagement.continue');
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

// 2026-12-07: the planning papers — understanding the entity, the internal control (and its management letter), the planning memo.
Route::get('/{id}/understanding', [\App\Http\Controllers\Api\PlanningController::class, 'understanding'])->middleware('can:clients.view')->name('api.clients.understanding');
Route::put('/{id}/understanding', [\App\Http\Controllers\Api\PlanningController::class, 'saveUnderstanding'])->middleware('can:clients.manage')->name('api.clients.understanding.save');
Route::get('/{id}/controls', [\App\Http\Controllers\Api\PlanningController::class, 'controls'])->middleware('can:clients.view')->name('api.clients.controls');
Route::put('/{id}/controls', [\App\Http\Controllers\Api\PlanningController::class, 'saveControls'])->middleware('can:clients.manage')->name('api.clients.controls.save');
Route::get('/{id}/controls/letter', [\App\Http\Controllers\Api\PlanningController::class, 'letter'])->middleware('can:clients.view')->name('api.clients.controls.letter');
Route::get('/{id}/planning-memo', [\App\Http\Controllers\Api\PlanningController::class, 'memo'])->middleware('can:clients.view')->name('api.clients.memo');
Route::put('/{id}/planning-memo', [\App\Http\Controllers\Api\PlanningController::class, 'saveMemo'])->middleware('can:clients.manage')->name('api.clients.memo.save');
Route::get('/{id}/planning-memo/export', [\App\Http\Controllers\Api\PlanningController::class, 'memoExport'])->middleware('can:clients.view')->name('api.clients.memo.export');

Route::get('/{id}/materiality',[MaterialityController::class, 'show'])->middleware('can:clients.view')->name('api.clients.materiality');
Route::put('/{id}/materiality', [MaterialityController::class, 'save'])->middleware('can:clients.manage')->name('api.clients.materiality.save');
Route::post('/{id}/materiality/approve', [MaterialityController::class, 'approve'])->middleware('can:clients.manage')->middleware('once')->name('api.clients.materiality.approve');

Route::get('/{id}/procedures', [ProceduresController::class, 'show'])->middleware('can:clients.view')->name('api.clients.procedures');
Route::get('/{id}/procedures/export', [ProceduresController::class, 'export'])->middleware('can:clients.view')->name('api.clients.procedures.export');
// خطة 9/10 (البند 5): the entity's profile (size, type), before the {area} routes.
Route::put('/{id}/procedure-profile', [ProceduresController::class, 'profile'])->middleware('can:clients.manage')->name('api.clients.procedures.profile');
Route::put('/{id}/procedures/{area}', [ProceduresController::class, 'save'])->where('area', '[a-z_]+')->middleware('can:clients.manage')->name('api.clients.procedures.save');
Route::post('/{id}/procedures/complete', [ProceduresController::class, 'complete'])->middleware('can:clients.manage')->middleware('once')->name('api.clients.procedures.complete');
Route::post('/{id}/procedures/{area}/procedures', [ProceduresController::class, 'add'])->where('area', '[a-z_]+')->middleware('can:clients.manage')->name('api.clients.procedures.add');
Route::delete('/{id}/procedures/{area}/procedures/{procedure}', [ProceduresController::class, 'destroy'])->where('area', '[a-z_]+')->where('procedure', '[A-Za-z0-9_.-]+')->middleware('can:clients.manage')->name('api.clients.procedures.destroy');
Route::post('/{id}/procedures/{area}/sign', [ProceduresController::class, 'sign'])->where('area', '[a-z_]+')->middleware('can:clients.manage')->middleware('once')->name('api.clients.procedures.sign');
// 2026-12-13 (خطة 9/10، البند 1): the exceptions register, and a higher role's approval of each.
Route::get('/{id}/exceptions', [ProceduresController::class, 'exceptions'])->middleware('can:clients.view')->name('api.clients.exceptions');
Route::post('/{id}/exceptions/{exception}/decide', [ProceduresController::class, 'decideException'])->whereNumber('exception')->middleware('can:clients.manage')->middleware('once')->name('api.clients.exceptions.decide');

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
Route::put('/{id}/requests/{request}/papers', [RequestsController::class, 'papers'])->whereNumber('request')->middleware('can:clients.manage')->name('api.clients.requests.papers');
Route::put('/{id}/requests/{request}/files/{file}', [RequestsController::class, 'moveFile'])->whereNumber('request')->whereNumber('file')->middleware('can:clients.manage')->name('api.clients.requests.files.move');
Route::delete('/{id}/requests/{request}', [RequestsController::class, 'destroy'])->whereNumber('request')->middleware('can:clients.manage')->name('api.clients.requests.destroy');
Route::post('/{id}/requests/{request}/files', [RequestsController::class, 'upload'])->whereNumber('request')->middleware('can:clients.manage')->name('api.clients.requests.upload');
Route::get('/{id}/files/{file}/download', [RequestsController::class, 'download'])->whereNumber('file')->middleware('can:clients.view')->name('api.clients.files.download');
Route::delete('/{id}/files/{file}', [RequestsController::class, 'destroyFile'])->whereNumber('file')->middleware('can:clients.manage')->name('api.clients.files.destroy');

// The audit program under the name the pages' client calls it (BK-12): the same as /procedures.
Route::get('/{id}/program', [ProceduresController::class, 'show'])->middleware('can:clients.view')->name('api.clients.program');

// 2026-12-08: the last papers of the year — the acceptance and the team's independence, the journal entries test, the
// partner's final review, the file's closure and archive (with its audit trail). App\Http\Controllers\Api\FileClosingController.
Route::get('/{id}/acceptance-review', [\App\Http\Controllers\Api\FileClosingController::class, 'acceptance'])->middleware('can:clients.view')->name('api.clients.acceptance');
Route::put('/{id}/acceptance-review', [\App\Http\Controllers\Api\FileClosingController::class, 'saveAcceptance'])->middleware('can:clients.manage')->name('api.clients.acceptance.save');
Route::post('/{id}/acceptance-review/declaration', [\App\Http\Controllers\Api\FileClosingController::class, 'declare'])->middleware('can:clients.view')->name('api.clients.acceptance.declare');
Route::get('/{id}/journals', [\App\Http\Controllers\Api\FileClosingController::class, 'journals'])->middleware('can:clients.view')->name('api.clients.journals');
Route::post('/{id}/journals', [\App\Http\Controllers\Api\FileClosingController::class, 'readJournals'])->middleware(['can:clients.manage', 'once'])->name('api.clients.journals.read');
Route::put('/{id}/journals', [\App\Http\Controllers\Api\FileClosingController::class, 'saveJournals'])->middleware('can:clients.manage')->name('api.clients.journals.save');
Route::get('/{id}/journals/search', [\App\Http\Controllers\Api\FileClosingController::class, 'searchJournals'])->middleware('can:clients.view')->name('api.clients.journals.search');
Route::get('/{id}/partner-review', [\App\Http\Controllers\Api\FileClosingController::class, 'partnerReview'])->middleware('can:clients.view')->name('api.clients.partner-review');
Route::put('/{id}/partner-review', [\App\Http\Controllers\Api\FileClosingController::class, 'saveMatters'])->middleware('can:clients.manage')->name('api.clients.partner-review.save');
Route::post('/{id}/partner-review/questions', [\App\Http\Controllers\Api\FileClosingController::class, 'ask'])->middleware('can:clients.manage')->name('api.clients.partner-review.ask');
Route::put('/{id}/partner-review/questions/{question}', [\App\Http\Controllers\Api\FileClosingController::class, 'question'])->whereNumber('question')->middleware('can:clients.manage')->name('api.clients.partner-review.question');
Route::post('/{id}/partner-review/eqr', [\App\Http\Controllers\Api\FileClosingController::class, 'eqr'])->middleware('can:clients.view')->name('api.clients.partner-review.eqr');
Route::post('/{id}/partner-review/conclude', [\App\Http\Controllers\Api\FileClosingController::class, 'conclude'])->middleware('can:clients.manage')->name('api.clients.partner-review.conclude');
Route::get('/{id}/closure', [\App\Http\Controllers\Api\FileClosingController::class, 'closure'])->middleware('can:clients.view')->name('api.clients.closure');
Route::post('/{id}/closure', [\App\Http\Controllers\Api\FileClosingController::class, 'close'])->middleware(['can:clients.manage', 'once'])->name('api.clients.closure.close');
Route::post('/{id}/closure/amendments', [\App\Http\Controllers\Api\FileClosingController::class, 'amend'])->middleware('can:clients.manage')->name('api.clients.closure.amend');
Route::get('/{id}/audit-trail', [\App\Http\Controllers\Api\FileClosingController::class, 'trail'])->middleware('can:clients.view')->name('api.clients.audit-trail');
Route::get('/{id}/audit-trail/export', [\App\Http\Controllers\Api\FileClosingController::class, 'trailExport'])->middleware('can:clients.view')->name('api.clients.audit-trail.export');

// 2026-12-09 (feature 2): the hours each member spends on a client's year, and its fee and budget (the partner's only).
Route::get('/{id}/time', [\App\Http\Controllers\Api\PracticeController::class, 'time'])->middleware('can:clients.view')->name('api.clients.time');
Route::post('/{id}/time', [\App\Http\Controllers\Api\PracticeController::class, 'storeTime'])->middleware('can:clients.view')->middleware('once')->name('api.clients.time.store');
Route::delete('/{id}/time/{entry}', [\App\Http\Controllers\Api\PracticeController::class, 'destroyTime'])->whereNumber('entry')->middleware('can:clients.view')->name('api.clients.time.destroy');
Route::put('/{id}/fee', [\App\Http\Controllers\Api\PracticeController::class, 'saveFee'])->middleware('can:clients.view')->middleware('once')->name('api.clients.fee');
// 2026-12-09 (feature 5): the client year's tax checks (VAT reconciliation, withholding tax, transfer pricing).
Route::get('/{id}/tax-checks', [\App\Http\Controllers\Api\TaxChecksController::class, 'show'])->middleware('can:clients.view')->name('api.clients.tax-checks');
Route::put('/{id}/tax-checks', [\App\Http\Controllers\Api\TaxChecksController::class, 'save'])->middleware('can:clients.manage')->name('api.clients.tax-checks.save');
