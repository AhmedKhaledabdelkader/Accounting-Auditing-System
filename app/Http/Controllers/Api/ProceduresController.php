<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Services\Audit\AuditProcedures;
use App\Services\Audit\ProceduresExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * 7. The audit program of a client's year over the API (ISA 330/500): each area's procedures (the program's and the
 * accountant's own), each answered (done, exception, not applicable) with its reference, note and evidence (a requirement
 * of the area), the area's conclusion, its sign-offs (prepared, then reviewed by another), and the program as a workbook.
 */
class ProceduresController extends Controller
{
    use ClientYear;

    public function __construct(private readonly AuditProcedures $procedures) {}

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        if ($locked = $this->locked($company, $year, 'procedures')) {
            return $locked;
        }
        $p = $this->procedures->build($company, $year);

        return response()->json(['year' => $year, 'areas' => $p['areas'], 'totals' => $p['totals']]);
    }

    /** One area's answers: each procedure's status, reference, note and evidence (by the procedure's code), its conclusion, or not applicable. */
    public function save(Request $request, string $id, string $area): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! $this->known($area)) {
            return $this->notFound(__('api_engagement.not_found.area'));
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'],
            'status' => ['nullable', 'array'], 'status.*' => ['nullable', Rule::in(config('audit_procedures.statuses'))],
            'ref' => ['nullable', 'array'], 'ref.*' => ['nullable', 'string', 'max:80'],
            'note' => ['nullable', 'array'], 'note.*' => ['nullable', 'string', 'max:1000'],
            'request' => ['nullable', 'array'], 'request.*' => ['nullable', 'integer'],
            'conclusion' => ['nullable', 'string', 'max:3000'], 'na' => ['nullable', 'boolean'], 'na_reason' => ['nullable', 'string', 'max:500']]);
        $plan = AuditPlan::of($company, (int) $data['year']);
        $ids = array_column(AuditProcedures::requirementsOf(AuditProcedures::catalogue()[$area], AuditProcedures::requests($company, (int) $data['year'])), 'id');
        $changed = AuditProcedures::saveArea($plan, $area, $data, $request->user(), $ids);
        $this->keep($plan, $request);

        return response()->json(['changed' => $changed] + $this->area($company, (int) $data['year'], $area));
    }

    /** A procedure of the accountant's own on an area: its `id` (c1, c2…) is returned. */
    public function add(Request $request, string $id, string $area): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! $this->known($area)) {
            return $this->notFound(__('api_engagement.not_found.area'));
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'text' => ['required', 'string', 'max:1000'],
            'type' => ['required', Rule::in(config('audit_procedures.types'))],
            'assertions' => ['nullable', 'array'], 'assertions.*' => [Rule::in(config('audit_procedures.assertions'))]]);
        $plan = AuditPlan::of($company, (int) $data['year']);
        $made = AuditProcedures::addProcedure($plan, $area, $data['text'], $data['assertions'] ?? [], $data['type']);
        $this->keep($plan, $request);

        return response()->json(['id' => $made] + $this->area($company, (int) $data['year'], $area), 201);
    }

    /** Deletes a procedure of the accountant's own (the program's own can't be deleted: mark them not applicable). */
    public function destroy(Request $request, string $id, string $area, string $procedure): JsonResponse|Response
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! $this->known($area)) {
            return $this->notFound(__('api_engagement.not_found.area'));
        }
        $year = $this->yearOf($request, $company, true);
        $plan = AuditPlan::of($company, $year);
        if (! AuditProcedures::deleteProcedure($plan, $area, $procedure)) {
            return $this->notFound(__('api_engagement.not_found.procedure'));
        }
        $this->keep($plan, $request);

        return response()->noContent();
    }

    /** The area's sign-off: `prepared` (every procedure answered, no requirement awaited) or `reviewed` (by another); `off` takes it back. */
    public function sign(Request $request, string $id, string $area): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! $this->known($area)) {
            return $this->notFound(__('api_engagement.not_found.area'));
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'role' => ['required', Rule::in(['prepared', 'reviewed'])],
            'off' => ['nullable', 'boolean']]);
        $plan = AuditPlan::of($company, (int) $data['year']);
        $awaited = count(array_filter(AuditProcedures::requirementsOf(AuditProcedures::catalogue()[$area], AuditProcedures::requests($company, (int) $data['year'])), fn ($r) => $r['awaited']));
        if (($error = AuditProcedures::sign($plan, $area, $data['role'], $request->user(), (bool) ($data['off'] ?? false), $awaited)) !== null) {
            $this->refuse('role', __("audit_plan.procedures.errors.{$error}"));
        }
        $this->keep($plan, $request);

        return response()->json($this->area($company, (int) $data['year'], $area));
    }

    public function export(Request $request, string $id): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $request->validate(['area' => ['nullable', Rule::in(array_keys(AuditProcedures::catalogue()))]]);
        $year = $this->yearOf($request, $company);
        $only = $request->query('area');
        $bytes = ProceduresExport::xlsx($company, $year, $this->procedures->build($company, $year), $only);
        $name = __('audit_plan.procedures.title')." - {$company->name_ar} - {$year}".($only ? ' - '.AuditProcedures::catalogue()[$only]['code'] : '').'.xlsx';

        return response($bytes, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"audit-program-{$year}.xlsx\"; filename*=UTF-8''".rawurlencode($name)]);
    }

    private function known(string $area): bool
    {
        return array_key_exists($area, AuditProcedures::catalogue());
    }

    private function area(Company $company, int $year, string $key): array
    {
        return ['area' => collect($this->procedures->build($company, $year)['areas'])->firstWhere('key', $key)];
    }

    private function keep(AuditPlan $plan, Request $request): void
    {
        $plan->updated_by = $request->user()->id;
        $plan->save();
    }
}
