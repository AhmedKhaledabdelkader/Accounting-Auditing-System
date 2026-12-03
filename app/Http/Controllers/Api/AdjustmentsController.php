<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\AdjustmentsController as Page;
use App\Models\AdjustingEntry;
use App\Models\AuditLog;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Models\Misstatement;
use App\Services\Engagement\AdjustingEntries;
use App\Services\Engagement\Misstatements;
use App\Support\SpreadsheetFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * 10. The adjusting entries of a client's year over the API (the adjusted trial balance) and the summary of misstatements
 * (ISA 450): entries typed or imported from a workbook, each proposed → accepted → posted (or rejected: then a misstatement),
 * the misstatements typed and those the samples found and projected, and their totals against the approved materiality.
 */
class AdjustmentsController extends Controller
{
    use ClientYear;

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        if ($locked = $this->locked($company, $year, 'adjustments')) {
            return $locked;
        }
        $run = AdjustingEntries::run($company, $year);
        $version = MaterialityVersion::current($company, $year);
        $plan = AuditPlan::of($company, $year);

        return response()->json(['year' => $year, 'run_id' => $run?->id, 'accounts' => array_values(AdjustingEntries::accounts($run)),
            'entries' => AdjustingEntry::with('lines')->where('company_id', $company->id)->where('year', $year)->orderBy('number')->get()->map(fn ($e) => self::entry($e))->all(),
            'misstatements' => Misstatements::rows($company, $year, $plan, $version), 'totals' => Misstatements::totals($company, $year, $plan, $version),
            'materiality_version' => $version === null ? null : MaterialityController::version($version)]);
    }

    /** An entry typed: two lines or more on accounts of the year's trial balance (their `row`), each a debit or a credit, balanced. */
    public function store(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'description' => ['required', 'string', 'max:1000'],
            'type' => ['required', Rule::in(['adjusting', 'reclassification'])], 'lines' => ['required', 'array', 'min:2', 'max:30'],
            'lines.*.row' => ['nullable', 'integer'], 'lines.*.debit' => ['nullable', 'numeric', 'min:0'], 'lines.*.credit' => ['nullable', 'numeric', 'min:0']]);
        $year = (int) $data['year'];
        if (($run = AdjustingEntries::run($company, $year)) === null) {
            $this->refuse('entry', __('engagement.entries.errors.no_trial_balance'));
        }
        $check = AdjustingEntries::check(array_values(array_filter($data['lines'], fn ($l) => ($l['row'] ?? null) !== null)), AdjustingEntries::accounts($run));
        if ($check['error'] !== null) {
            $this->refuse('lines', __("engagement.entries.errors.{$check['error']}", $check['params']));
        }
        $entry = AdjustingEntries::create($company, $year, $run, $check['lines'], trim($data['description']), $data['type'], $request->user());

        return response()->json(self::entry($entry->load('lines')), 201);
    }

    /** Entries from a workbook (entry number, account code or name, debit, credit, description): those that balance are saved, the rest refused with why. */
    public function import(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'file' => ['required', 'file', SpreadsheetFile::rule(), 'max:20480']]);
        $year = (int) $data['year'];
        if (($run = AdjustingEntries::run($company, $year)) === null) {
            $this->refuse('file', __('engagement.entries.errors.no_trial_balance'));
        }
        try {
            $r = AdjustingEntries::import($company, $year, $run, (string) $request->file('file')->getRealPath(), $request->file('file')->getClientOriginalName(), $request->user());
        } catch (Throwable) {
            $this->refuse('file', __('engagement.entries.errors.unreadable'));
        }

        return response()->json(['saved' => AdjustingEntry::with('lines')->whereIn('id', $r['saved'])->orderBy('number')->get()->map(fn ($e) => self::entry($e))->all(), 'refused' => $r['refused']]);
    }

    /** accept, post (posted entries make the adjusted trial balance), unpost, reject (it becomes a misstatement), reopen. */
    public function move(Request $request, string $id, int $entry): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $e = AdjustingEntry::find($entry);
        if ($e === null || $e->company_id !== $company->id) {
            return $this->notFound(__('api_engagement.not_found.entry'));
        }
        $action = $request->validate(['action' => ['required', Rule::in(['accept', 'post', 'unpost', 'reject', 'reopen'])]])['action'];
        if (($error = AdjustingEntries::move($company, $e, $action, $request->user())) !== null) {
            $this->refuse('action', __("engagement.entries.errors.{$error}"));
        }

        return response()->json(self::entry($e->fresh('lines')));
    }

    public function storeMisstatement(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = Page::misstatementFields($request);
        $m = Misstatement::create($data + ['office_id' => $company->office_id, 'company_id' => $company->id, 'source' => 'manual', 'created_by' => $request->user()->id]);
        AuditLog::record($company, $m->year, 'create', 'misstatement', $m->id, null, $m->only(['kind', 'description', 'amount']));

        return response()->json($this->row($company, $m), 201);
    }

    /** The whole misstatement (one typed by hand only), or only `corrected` (any). */
    public function updateMisstatement(Request $request, string $id, int $misstatement): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($m = $this->misstatement($company, $misstatement)) === null) {
            return $this->notFound(__('api_engagement.not_found.misstatement'));
        }
        $before = $m->only(['kind', 'amount', 'corrected', 'description']);
        if ($request->has('corrected') && ! $request->has('description')) {
            $m->update(['corrected' => (bool) $request->validate(['corrected' => ['required', 'boolean']])['corrected']]);
        } else {
            if ($m->source !== 'manual') {
                $this->refuse('description', __('api_engagement.misstatement_not_manual'));
            }
            $m->update(Page::misstatementFields($request));
        }
        AuditLog::record($company, $m->year, 'update', 'misstatement', $m->id, $before, $m->only(array_keys($before)));

        return response()->json($this->row($company, $m));
    }

    /** Deletes a misstatement typed by hand (those of the entries and the samples follow them). */
    public function destroyMisstatement(Request $request, string $id, int $misstatement): JsonResponse|Response
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $m = $this->misstatement($company, $misstatement);
        if ($m === null || $m->source !== 'manual') {
            return $this->notFound(__('api_engagement.not_found.misstatement'));
        }
        AuditLog::record($company, $m->year, 'delete', 'misstatement', $m->id, $m->only(['kind', 'description', 'amount']));
        $m->delete();

        return response()->noContent();
    }

    private function misstatement(Company $company, int $id): ?Misstatement
    {
        $m = Misstatement::find($id);

        return $m !== null && $m->company_id === $company->id ? $m : null;
    }

    /** A misstatement as the summary lists it (Misstatements::rows), with whether it is clearly trivial. */
    private function row(Company $company, Misstatement $m): array
    {
        $rows = Misstatements::rows($company, $m->year, AuditPlan::of($company, $m->year), MaterialityVersion::current($company, $m->year));

        return collect($rows)->firstWhere('id', $m->id);
    }

    public static function entry(AdjustingEntry $e): array
    {
        return ['id' => $e->id, 'year' => $e->year, 'number' => $e->number, 'type' => $e->type, 'status' => $e->status, 'description' => $e->description,
            'source_type' => $e->source_type, 'source_ref' => $e->source_ref, 'total' => $e->total(), 'posted_at' => $e->posted_at?->toIso8601String(),
            'lines' => $e->lines->map(fn ($l) => ['row' => $l->row, 'account_code' => $l->account_code, 'account_name' => $l->account_name,
                'debit' => (float) $l->debit, 'credit' => (float) $l->credit])->values()->all(),
            'created_at' => $e->created_at?->toIso8601String()];
    }
}
