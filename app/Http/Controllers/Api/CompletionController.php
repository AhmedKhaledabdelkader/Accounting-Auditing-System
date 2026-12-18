<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\CompletionController as Page;
use App\Http\Controllers\Portal\LettersController;
use App\Models\AuditLog;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Models\ReviewNote;
use App\Services\Documents\AuditorReport;
use App\Services\Documents\EngagementFacts;
use App\Services\Engagement\Misstatements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 16. The completion memo of a client's year over the API (ISA 560/570/580), and 17. the release: the opinion (ISA
 * 700/705/706) and its paragraphs, the auditor's report's own details, the partner's approval then the issue (kept with the
 * report's fingerprint, never changed after), and the auditor's report (تقرير المراجع) as Word.
 */
class CompletionController extends Controller
{
    use ClientYear;

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'completion')
            ?? response()->json(['year' => $year, 'completion' => (object) (AuditPlan::of($company, $year)->completion ?? [])]);
    }

    /** The memo as a whole: a field left out is cleared. */
    public function save(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(Page::completionRules());
        $plan = AuditPlan::of($company, (int) $d['year']);
        $before = $plan->completion;
        $plan->completion = array_filter(array_diff_key($d, ['year' => 1]), fn ($v) => $v !== null && $v !== '');
        $plan->updated_by = $request->user()->id;
        $plan->save();
        AuditLog::record($company, (int) $d['year'], 'update', 'completion', $plan->id, $before, $plan->completion);

        return response()->json(['year' => (int) $d['year'], 'completion' => (object) $plan->completion]);
    }

    public function release(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'release') ?? response()->json($this->state($company, $year));
    }

    /** The opinion and the report's details, as a whole (a field left out is cleared); refused once issued. */
    public function saveRelease(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $d = $request->validate(Page::releaseRules());
        $plan = AuditPlan::of($company, (int) $d['year']);
        if (! empty($plan->release['issued_at'])) {
            $this->refuse('release', __('engagement.release.already_issued'));
        }
        if ($d['opinion'] !== 'unmodified' && trim((string) ($d['basis'] ?? '')) === '') {
            $this->refuse('basis', __('engagement.release.basis_required'));
        }
        // 2026-12-13 (تقرير الفحص #17): the statements' approval (note «اعتماد القوائم») is never after the auditor's report.
        $approval = \App\Services\Audit\Materiality::report($company, (int) $d['year'])?->inputs['approval.date'] ?? null;
        if (! empty($d['report_date']) && is_string($approval) && $approval !== '' && substr($approval, 0, 10) > substr((string) $d['report_date'], 0, 10)) {
            $this->refuse('report_date', __('engagement.release.approval_after_report', ['approval' => substr($approval, 0, 10), 'report' => substr((string) $d['report_date'], 0, 10)]));
        }
        $before = $plan->release;
        $plan->release = array_filter(array_diff_key($d, ['year' => 1]), fn ($v) => $v !== null && $v !== '' && $v !== []);
        $plan->updated_by = $request->user()->id;
        $plan->save();
        AuditLog::record($company, (int) $d['year'], 'update', 'release', $plan->id, $before, $plan->release);

        return response()->json($this->state($company, (int) $d['year']));
    }

    /** The final issue: the partner's approval valid, nothing blocking the release. */
    public function issue(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        $reportDate = (string) (AuditPlan::of($company, $year)->release['report_date'] ?? '');
        $approval = \App\Services\Audit\Materiality::report($company, $year)?->inputs['approval.date'] ?? null;
        if ($reportDate !== '' && is_string($approval) && $approval !== '' && substr($approval, 0, 10) > substr($reportDate, 0, 10)) {
            $this->refuse('report_date', __('engagement.release.approval_after_report', ['approval' => substr($approval, 0, 10), 'report' => substr($reportDate, 0, 10)]));
        }
        if (($error = Page::issueRelease($company, $year, $request->user())) !== null) {
            $this->refuse('release', __($error));
        }

        return response()->json($this->state($company, $year));
    }

    /** The auditor's report as the release holds it, as Word (a draft until issued). */
    public function report(Request $request, string $id): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $plan = AuditPlan::of($company, $year);
        $opinion = (string) ($plan->release['opinion'] ?? 'unmodified');
        $name = 'تقرير المراجع - '.__("engagement.release.opinions.{$opinion}", [], 'ar').' - '.$company->name_ar.' - '.$year.(empty($plan->release['issued_at']) ? ' (مسودة)' : '').'.docx';

        return response(app(AuditorReport::class)->build(new EngagementFacts($company, $year)), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => LettersController::disposition(str_replace(['/', chr(92), ':', '*', '?', '"', '<', '>', '|'], '-', $name))]);
    }

    /**
     * The release as the page shows it: what was saved, the report's options as they will be printed (defaults filled), the
     * library texts filled for the client, the misstatements' totals, the reviewer's notes still open, and the issue.
     */
    private function state(Company $company, int $year): array
    {
        $plan = AuditPlan::of($company, $year);
        $version = MaterialityVersion::current($company, $year);
        $release = (array) ($plan->release ?? []);
        $facts = new EngagementFacts($company, $year);
        $options = AuditorReport::options($facts, $release, (array) ($plan->completion ?? []));

        return ['year' => $year, 'release' => (object) array_diff_key($release, array_flip(['issued_at', 'issued_by', 'issued_name', 'snapshot'])),
            'issued' => empty($release['issued_at']) ? null : ['at' => $release['issued_at'], 'by' => $release['issued_name'] ?? null, 'snapshot' => $release['snapshot'] ?? null],
            'report' => $options, 'library' => AuditorReport::library($facts, $options), 'partners' => ($company->office ?? \App\Models\Office::find($company->office_id))?->documentProfile()['partners'] ?? [],
            'completion' => (object) ($plan->completion ?? []), 'totals' => Misstatements::totals($company, $year, $plan, $version),
            'open_notes' => ReviewNote::where('company_id', $company->id)->where('year', $year)->where('status', '!=', ReviewNote::CLOSED)->orderBy('id')->get()
                ->map(fn ($n) => EngagementController::note($n))->all()];
    }
}
