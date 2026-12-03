<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\Audit\Materiality;
use App\Services\Audit\RevenueSampling;
use App\Services\Audit\SamplingActions;
use App\Services\Audit\SamplingExport;
use App\Support\ClientFileSource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** 12. The materiality of a client's year, and 13. its revenue sample (the sales list, the sample drawn, the working paper). */
class AuditPlanController extends Controller
{
    public function __construct(private readonly Materiality $materiality, private readonly RevenueSampling $sampling) {}

    public function materiality(Request $request, Company $company): View
    {
        $year = FindingsController::year($request, $company);
        if ($locked = EngagementController::lockedView($request, $company, $year, 'materiality')) {
            return $locked;
        }

        return view('portal.file.materiality', ['company' => $company, 'active' => 'materiality', 'year' => $year,
            'm' => $this->materiality->build($company, $year, $request->query('source')), 'canManage' => $request->user()->can('clients.manage'),
            'versions' => \App\Services\Engagement\MaterialityVersions::of($company, $year)]);
    }

    /** The approval's fields (the page's and the API's). */
    public static function approveRules(): array
    {
        return ['year' => ['required', 'integer', 'between:2000,2100'], 'rationale' => ['nullable', 'string', 'max:2000'],
            'change_reason' => ['nullable', 'string', 'max:2000'], 'stage' => ['nullable', Rule::in(['planning', 'final'])],
            'specific' => ['nullable', 'array', 'max:20'], 'specific.*.area' => ['nullable', 'string', 'max:40'], 'specific.*.amount' => ['nullable', 'numeric', 'min:0'],
            'specific.*.reason' => ['nullable', 'string', 'max:500']];
    }

    /** Approves the working paper as a new version of the materiality (the justification required; a change says why). */
    public function approveMateriality(Request $request, Company $company, \App\Services\Engagement\MaterialityVersions $versions): RedirectResponse
    {
        $data = $request->validate(self::approveRules());
        $made = $versions->approve($company, (int) $data['year'], $request->user(), $data['rationale'] ?? null, $data['change_reason'] ?? null,
            (array) ($data['specific'] ?? []), $data['stage'] ?? 'planning');
        if (is_string($made)) {
            return back()->withInput()->withErrors(['approve' => __("engagement.materiality.errors.{$made}")], 'approve');
        }

        return redirect()->route('clients.file.materiality', [$company, 'year' => $data['year']])
            ->with('status', __('engagement.materiality.approved', ['version' => $made->version]));
    }

    /**
     * The working paper's four steps, validated (the page's form and the API's): the year, and the choice to keep
     * (Materiality::save).
     *
     * @return array{year: int, choice: array}
     */
    public static function materialityInput(Request $request): array
    {
        $bases = array_keys(config('audit.materiality.bases'));
        $data = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2100'],
            // Step 1: where the measures come from.
            'source' => ['nullable', Rule::in(Materiality::SOURCES)],
            // Step 2: the percentage on each basis, and the bases taken (counted in the highest and the average).
            'percents' => ['required', 'array'],
            'percents.*' => ['required', 'numeric', 'gt:0', 'max:50'],
            'bases' => ['required', 'array', 'min:1'],
            'bases.*' => [Rule::in($bases)],
            // Step 3: one basis, the highest or the average.
            'choice' => ['required', Rule::in([...$bases, ...Materiality::AGGREGATES])],
            // Step 4.
            'performance_percent' => ['required', 'numeric', 'between:10,100'],
            'trivial_percent' => ['required', 'numeric', 'between:1,20'],
            'round' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);
        if (array_diff(array_keys($data['percents']), $bases) !== []) {
            throw ValidationException::withMessages(['percents' => __('audit_plan.materiality.unknown_basis')]);
        }
        if (! in_array($data['choice'], [...$data['bases'], ...Materiality::AGGREGATES], true)) {
            throw ValidationException::withMessages(['choice' => __('audit_plan.materiality.choice_not_taken')]);
        }
        return ['year' => (int) $data['year'], 'choice' => [
            'source' => $data['source'] ?? 'statements', 'percents' => array_map('floatval', $data['percents']), 'bases' => array_values($data['bases']), 'choice' => $data['choice'],
            'performance_percent' => (float) $data['performance_percent'], 'trivial_percent' => (float) $data['trivial_percent'],
            'round' => (bool) ($data['round'] ?? false), 'reason' => $data['reason'] ?? null,
        ]];
    }

    public function saveMateriality(Request $request, Company $company): RedirectResponse
    {
        $data = self::materialityInput($request);
        $this->materiality->save($company, (int) $data['year'], $data['choice'], $request->user()->id);

        return redirect()->route('clients.file.materiality', [$company, 'year' => $data['year']])->with('status', __('audit_plan.saved'));
    }

    public function sampling(Request $request, Company $company, SamplingActions $actions): View
    {
        $year = FindingsController::year($request, $company);
        if ($locked = EngagementController::lockedView($request, $company, $year, 'sampling')) {
            return $locked;
        }

        return view('portal.file.sampling', ['company' => $company, 'active' => 'sampling', 'year' => $year, 'canManage' => $request->user()->can('clients.manage'),
            'clientFiles' => ClientFileSource::forPurpose($company->id, 'sales', $year)] + $actions->view($company, $year));
    }

    /** The client's sales list (Excel or PDF, uploaded or picked from the client's own uploads), read and kept; a new one drops the sample. */
    public function uploadSales(Request $request, Company $company, SamplingActions $actions): RedirectResponse
    {
        ClientFileSource::attach($request);
        $data = $request->validate(SamplingActions::salesRules($request));
        $count = $actions->storeSales($company, (int) $data['year'], $request->file('file'), $request->user());

        return redirect()->route('clients.file.sampling', [$company, 'year' => $data['year']])
            ->with('status', __('audit_plan.sampling.read', ['count' => $count]));
    }

    /** A new sample (SamplingActions::draw). */
    public function draw(Request $request, Company $company, SamplingActions $actions): RedirectResponse
    {
        ClientFileSource::attach($request);
        $data = $request->validate(SamplingActions::drawRules($request));
        $drawn = $actions->draw($company, $data, $request->file('statement'), $request->user());
        if ($drawn['error'] !== null) {
            return back()->withInput()->withErrors([$drawn['error'][0] => $drawn['error'][1]]);
        }

        return redirect()->route('clients.file.sampling', [$company, 'year' => (int) $data['year'], 'sample' => $drawn['id']])->with('status', __('audit_plan.sampling.drawn'));
    }

    /** The audited amount (and a note) of each entry of a sample: the misstatement and its projection follow. */
    public function results(Request $request, Company $company, string $sample, SamplingActions $actions): RedirectResponse
    {
        $data = $request->validate(SamplingActions::resultsRules());
        abort_unless($actions->results($company, $sample, $data, $request->user()), 404);

        return redirect()->route('clients.file.sampling', [$company, 'year' => $data['year'], 'sample' => $sample])->with('status', __('audit_plan.saved'));
    }

    public function deleteSample(Request $request, Company $company, string $sample, SamplingActions $actions): RedirectResponse
    {
        $year = (int) $request->validate(['year' => ['required', 'integer', 'between:2000,2100']])['year'];
        $actions->delete($company, $year, $sample, $request->user());

        return redirect()->route('clients.file.sampling', [$company, 'year' => $year])->with('status', __('audit_plan.sampling.deleted'));
    }

    public function export(Request $request, Company $company)
    {
        $year = FindingsController::year($request, $company);
        $m = $this->materiality->build($company, $year);
        $s = $this->sampling->build($company, $year, $m);
        $sample = collect($s['samples'])->firstWhere('id', $request->query('sample')) ?? $s['sample'];
        abort_if($sample === null, 404);
        $bytes = SamplingExport::xlsx($company, $year, $m, ['sample' => $sample] + $s);

        return response($bytes, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"revenue-sample-{$year}-{$sample['id']}.xlsx\"; filename*=UTF-8''".rawurlencode(__('audit_plan.sampling.title')." - {$company->name_ar} - {$year} - {$sample['id']}.xlsx")]);
    }
}
