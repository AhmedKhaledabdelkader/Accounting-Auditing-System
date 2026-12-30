<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Services\Audit\Materiality;
use App\Services\Audit\RevenueSampling;
use App\Services\Audit\SamplingActions;
use App\Services\Audit\SamplingExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * 13. The samples of a client's year over the API (ISA 530), the same as the sampling page (SamplingActions): the sales
 * list read and kept, a sample drawn on the approved performance materiality (on the list's revenue or any account of the
 * trial balance), the audited amounts of its entries (the misstatement found and projected follow), its removal, and its
 * working paper as a workbook.
 */
class SamplingController extends Controller
{
    use ClientYear;

    public function __construct(private readonly SamplingActions $actions) {}

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'sampling') ?? response()->json($this->state($company, $year));
    }

    /** The client's sales list (Excel, CSV or PDF — a PDF is read by the AI): kept on the year, the samples on the old one dropped. */
    public function sales(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(SamplingActions::salesRules($request));
        $read = $this->actions->storeSales($company, (int) $data['year'], $request->file('file'), $request->user());

        return response()->json(['read' => $read] + $this->state($company, (int) $data['year']));
    }

    public function draw(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(SamplingActions::drawRules($request));
        $drawn = $this->actions->draw($company, $data, $request->file('statement'), $request->user());
        if ($drawn['error'] !== null) {
            $this->refuse(...$drawn['error']);
        }
        try {
            return response()->json($this->sample($company, (int) $data['year'], $drawn['id']), 201);
        } catch (Throwable $e) {
            // Kept only when it can be shown: a failure after it was saved left another copy of it on every try.
            $this->actions->delete($company, (int) $data['year'], $drawn['id'], $request->user());
            throw $e;
        }
    }

    /** The audited amount and a note of each entry drawn, by the entry's `index`; the entries left out are cleared. */
    public function results(Request $request, string $id, string $sample): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(SamplingActions::resultsRules());
        if (! $this->actions->results($company, $sample, $data, $request->user())) {
            return $this->notFound(__('api_engagement.not_found.sample'));
        }

        return response()->json($this->sample($company, (int) $data['year'], $sample));
    }

    public function destroy(Request $request, string $id, string $sample): JsonResponse|Response
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        if (! $this->actions->delete($company, $year, $sample, $request->user())) {
            return $this->notFound(__('api_engagement.not_found.sample'));
        }

        return response()->noContent();
    }

    public function export(Request $request, string $id, string $sample, Materiality $materiality, RevenueSampling $sampling): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $m = $materiality->build($company, $year);
        $s = $sampling->build($company, $year, $m);
        $found = collect($s['samples'])->firstWhere('id', $sample);
        if ($found === null) {
            return $this->notFound(__('api_engagement.not_found.sample'));
        }

        return response(SamplingExport::xlsx($company, $year, $m, ['sample' => $found] + $s), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"revenue-sample-{$year}-{$sample}.xlsx\"; filename*=UTF-8''".rawurlencode(__('audit_plan.sampling.title')." - {$company->name_ar} - {$year} - {$sample}.xlsx")]);
    }

    /** The year's sampling: the list read (without its entries), its population and reconciliation, the samples, what can be sampled. */
    private function state(Company $company, int $year): array
    {
        $v = $this->actions->view($company, $year);
        $s = $v['s'];
        $sales = $s['sales'] === null ? null : ['name' => $s['sales']['name'] ?? null, 'kind' => $s['sales']['kind'] ?? null, 'columns' => (object) ($s['sales']['columns'] ?? []),
            'accounts' => array_values((array) ($s['sales']['accounts'] ?? [])), 'rows' => count($s['sales']['rows'] ?? []), 'read_at' => $s['sales']['read_at'] ?? null];

        return ['year' => $year, 'performance' => $s['performance'], 'approved' => $v['m']['approved'], 'sales' => $sales, 'population' => (object) $s['population'],
            'accounts' => $s['accounts'], 'reconciliation' => $s['reconciliation'], 'samples' => $s['samples'], 'default_assurance' => $v['defaultAssurance'],
            // Where a trial balance account's entries come from when no statement is uploaded with the sample: the accounts' file, then the journal.
            'entries_from' => array_values(array_filter([
                $sales === null ? null : ['type' => 'accounts_file', 'name' => $sales['name']],
                empty(($j = (array) (AuditPlan::of($company, $year)->journals ?? []))['all_lines']) || ! empty($j['truncated']) ? null : ['type' => 'journal', 'name' => $j['name'] ?? null],
            ])),
            'trial_balance_accounts' => array_values($v['tbAccounts']), 'trial_balance_main_accounts' => $v['mainAccounts']];
    }

    private function sample(Company $company, int $year, string $id): array
    {
        return collect($this->actions->view($company, $year)['s']['samples'])->firstWhere('id', $id);
    }
}
