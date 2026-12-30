<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Services\Audit\Materiality;
use App\Services\Engagement\Engagement;
use App\Services\Engagement\Misstatements;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * 13. The completion memo: subsequent events (ISA 560), going concern (ISA 570), the written representations (ISA 580).
 * 14. The partner's review and the release: the opinion (ISA 700/705/706) against the misstatements and the going concern,
 * the partner's approval, then the issue — kept as it was issued (the report, its fingerprint, who and when).
 */
class CompletionController extends Controller
{
    public const SUBSEQUENT = ['none', 'adjusting_recorded', 'non_adjusting_disclosed'];
    public const GOING_CONCERN = ['no_doubt', 'uncertainty_disclosed', 'uncertainty_not_disclosed', 'not_appropriate'];
    public const REPRESENTATIONS = ['received', 'refused'];

    public function __construct(private readonly Engagement $engagement) {}

    /** The completion memo's fields (the page's and the API's). */
    public static function completionRules(): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2100'],
            'subsequent_events' => ['nullable', Rule::in(self::SUBSEQUENT)], 'subsequent_note' => ['nullable', 'string', 'max:3000'], 'subsequent_to' => ['nullable', 'date'],
            'going_concern' => ['nullable', Rule::in(self::GOING_CONCERN)], 'going_concern_note' => ['nullable', 'string', 'max:3000'],
            'representations' => ['nullable', Rule::in(self::REPRESENTATIONS)], 'representations_date' => ['nullable', 'date'], 'representations_note' => ['nullable', 'string', 'max:3000']];
    }

    /** The release's fields: the opinion and its paragraphs, and the report's own details (App\Services\Documents\AuditorReport). */
    public static function releaseRules(): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2100'], 'opinion' => ['required', Rule::in(config('engagement.opinions'))],
            'basis' => ['nullable', 'string', 'max:6000'], 'emphasis' => ['nullable', 'string', 'max:3000'], 'other_matter' => ['nullable', 'string', 'max:3000'],
            // The report's own details (App\Services\Documents\AuditorReport): Article 20 violations, the signing partner and date.
            'gc_text' => ['nullable', 'string', 'max:3000'],
            'violations' => ['nullable', 'array'], 'violations.*' => [Rule::in(array_keys(config('auditor_report.legal.violations')))],
            'violations_other' => ['nullable', 'string', 'max:3000'], 'meeting_date' => ['nullable', 'string', 'max:40'],
            'framework' => ['nullable', Rule::in(['smes', 'full'])], 'governance' => ['nullable', Rule::in(['auto', 'yes', 'no'])],
            'governance_body' => ['nullable', Rule::in(array_keys(config('auditor_report.management.governance_bodies')))],
            'partner' => ['nullable', 'integer', 'min:0', 'max:50'], 'report_date' => ['nullable', 'date_format:Y-m-d'], 'report_date_hijri' => ['nullable', 'string', 'max:40']];
    }

    /**
     * The final issue: the partner approved, nothing blocking; kept with the report's fingerprint as it was issued.
     * Returns the refusal's message key, null when issued.
     */
    public static function issueRelease(Company $company, int $year, \App\Models\User $user): ?string
    {
        $e = app(Engagement::class);
        $s = $e->step($company, $year, 'release');
        $blocking = array_filter($e->blockersOf($company, $year, 'release'), fn ($b) => ! $b['soft']);
        $plan = AuditPlan::of($company, $year);
        if (! empty($plan->release['issued_at'])) {
            return 'engagement.release.already_issued';
        }
        if (! ($s['signoffs']['approved']['valid'] ?? false)) {
            return 'engagement.release.needs_partner';
        }
        if ($blocking !== []) {
            return 'engagement.release.blocked';
        }
        $report = Materiality::report($company, $year);
        $run = Materiality::run($company, $report);
        $plan->release = (array) $plan->release + ['issued_at' => now()->toIso8601String(), 'issued_by' => $user->id, 'issued_name' => $user->name,
            'snapshot' => ['report_id' => $report?->id, 'run_hash' => $run ? app(\App\Services\Statements\ReportSource::class)->hash($run) : null,
                'materiality_version' => MaterialityVersion::current($company, $year)?->version]];
        $plan->save();
        AuditLog::record($company, $year, 'issue', 'release', $plan->id, null, $plan->release['snapshot']);

        return null;
    }

    public function show(Request $request, Company $company): View
    {
        $year = Engagement::year($request, $company);
        if ($locked = EngagementController::lockedView($request, $company, $year, 'completion')) {
            return $locked;
        }

        return view('portal.file.completion', ['company' => $company, 'active' => 'completion', 'year' => $year,
            'c' => (array) (AuditPlan::of($company, $year)->completion ?? []), 'canManage' => $request->user()->can('clients.manage')]);
    }

    public function save(Request $request, Company $company): RedirectResponse
    {
        $d = $request->validate(self::completionRules());
        $plan = AuditPlan::of($company, (int) $d['year']);
        $before = $plan->completion;
        $plan->completion = array_filter(array_diff_key($d, ['year' => 1]), fn ($v) => $v !== null && $v !== '');
        $plan->updated_by = $request->user()->id;
        $plan->save();
        AuditLog::record($company, (int) $d['year'], 'update', 'completion', $plan->id, $before, $plan->completion);

        return redirect()->route('clients.file.completion', [$company, 'year' => $d['year']])->with('status', __('audit_plan.saved'));
    }

    public function release(Request $request, Company $company): View
    {
        $year = Engagement::year($request, $company);
        if ($locked = EngagementController::lockedView($request, $company, $year, 'release')) {
            return $locked;
        }
        $plan = AuditPlan::of($company, $year);
        $version = MaterialityVersion::current($company, $year);

        return view('portal.file.release', ['company' => $company, 'active' => 'release', 'year' => $year, 'e' => $this->engagement->status($company, $year),
            'r' => (array) ($plan->release ?? []), 'c' => (array) ($plan->completion ?? []), 'version' => $version,
            'totals' => Misstatements::totals($company, $year, $plan, $version), 'report' => Materiality::report($company, $year),
            'facts' => $facts = new \App\Services\Documents\EngagementFacts($company, $year),
            'ro' => $ro = \App\Services\Documents\AuditorReport::options($facts, (array) ($plan->release ?? []), (array) ($plan->completion ?? [])),
            'library' => \App\Services\Documents\AuditorReport::library($facts, $ro),
            'notes' => \App\Models\ReviewNote::where('company_id', $company->id)->where('year', $year)->where('status', '!=', 'closed')->orderBy('id')->get(),
            'canManage' => $request->user()->can('clients.manage')]);
    }

    public function saveRelease(Request $request, Company $company): RedirectResponse
    {
        $d = $request->validate(self::releaseRules());
        $plan = AuditPlan::of($company, (int) $d['year']);
        if (! empty($plan->release['issued_at'])) {
            return back()->withErrors(['release' => __('engagement.release.already_issued')]);
        }
        if ($d['opinion'] !== 'unmodified' && trim((string) ($d['basis'] ?? '')) === '') {
            return back()->withInput()->withErrors(['release' => __('engagement.release.basis_required')]);
        }
        $before = $plan->release;
        $plan->release = array_filter(array_diff_key($d, ['year' => 1]), fn ($v) => $v !== null && $v !== '' && $v !== []);
        $plan->updated_by = $request->user()->id;
        $plan->save();
        AuditLog::record($company, (int) $d['year'], 'update', 'release', $plan->id, $before, $plan->release);

        return redirect()->route('clients.file.release', [$company, 'year' => $d['year']])->with('status', __('audit_plan.saved'));
    }

    /** The auditor's report as the release step holds it, as Word (a draft until issued). */
    public function report(Request $request, Company $company): \Illuminate\Http\Response
    {
        $year = Engagement::year($request, $company);
        $facts = new \App\Services\Documents\EngagementFacts($company, $year);
        $plan = AuditPlan::of($company, $year);
        $opinion = (string) ($plan->release['opinion'] ?? 'unmodified');
        $name = 'تقرير المراجع - '.__("engagement.release.opinions.{$opinion}", [], 'ar').' - '.$company->name_ar.' - '.$year.(empty($plan->release['issued_at']) ? ' (مسودة)' : '').'.docx';

        return response(app(\App\Services\Documents\AuditorReport::class)->build($facts), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => LettersController::disposition(str_replace(['/', chr(92), ':', '*', '?', '"', '<', '>', '|'], '-', $name))]);
    }

    /** The final issue: the partner approved, nothing blocking; kept with the report's fingerprint as it was issued. */
    public function issue(Request $request, Company $company): RedirectResponse
    {
        $year = (int) $request->validate(['year' => ['required', 'integer', 'between:2000,2100']])['year'];
        if (($error = self::issueRelease($company, $year, $request->user())) !== null) {
            return back()->withErrors(['release' => __($error)]);
        }

        return redirect()->route('clients.file.release', [$company, 'year' => $year])->with('status', __('engagement.release.issued'));
    }
}
