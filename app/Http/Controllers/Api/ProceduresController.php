<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\EngagementException;
use App\Services\Audit\AuditProcedures;
use App\Services\Audit\ProceduresExport;
use App\Services\Engagement\Exceptions;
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

        return response()->json(['year' => $year, 'areas' => $p['areas'], 'totals' => $p['totals'], 'profile' => $p['profile'],
            'profile_options' => config('audit_procedures.profile')]);
    }

    /**
     * خطة 9/10 (البند 5): the entity's profile (size, type, reliance on controls), adapting the program's depth. A change
     * that makes procedures optional is logged; a professional requirement is never dropped (an area still closes only
     * with its reason, as an exception).
     */
    public function profile(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'],
            'size' => ['nullable', Rule::in(config('audit_procedures.profile.sizes'))], 'type' => ['nullable', Rule::in(config('audit_procedures.profile.types'))],
            'relies_on_controls' => ['nullable', 'boolean']]);
        $plan = AuditPlan::of($company, (int) $data['year']);
        $all = $plan->procedures ?? [];
        $before = AuditProcedures::profileOf($all);
        $all['profile'] = ['size' => $data['size'] ?? null, 'type' => $data['type'] ?? null, 'relies_on_controls' => (bool) ($data['relies_on_controls'] ?? false),
            'by' => $request->user()->name, 'at' => now()->toDateString()];
        $plan->procedures = $all;
        $this->keep($plan, $request);
        \App\Models\AuditLog::record($company, (int) $data['year'], 'procedures_profile', 'audit_plan', $plan->id,
            array_intersect_key($before, array_flip(['size', 'type', 'relies_on_controls'])), array_intersect_key($all['profile'], array_flip(['size', 'type', 'relies_on_controls'])));

        return $this->show($request->merge(['year' => (int) $data['year']]), $id);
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
        // The yellow lock (خطة 9/10): «لا ينطبق» and an alternative procedure are kept only with a written reason.
        foreach ((array) ($data['status'] ?? []) as $code => $st) {
            if (isset(Exceptions::YELLOW_STATUSES[$st]) && trim((string) ($data['note'][$code] ?? '')) === '') {
                $this->refuse("note.{$code}", __('audit_plan.procedures.errors.reason_required', ['code' => $code]));
            }
        }
        if (! empty($data['na']) && trim((string) ($data['na_reason'] ?? '')) === '') {
            $this->refuse('na_reason', __('audit_plan.procedures.errors.area_reason_required'));
        }
        $plan = AuditPlan::of($company, (int) $data['year']);
        $ids = array_column(AuditProcedures::requirementsOf(AuditProcedures::catalogue()[$area], AuditProcedures::requests($company, (int) $data['year'])), 'id');
        $changed = AuditProcedures::saveArea($plan, $area, $data, $request->user(), $ids);
        $this->keep($plan, $request);
        Exceptions::sync($company, (int) $data['year'], $area, $plan->procedures['areas'][$area] ?? [], $request->user());

        return response()->json(['changed' => $changed] + $this->area($company, (int) $data['year'], $area));
    }

    /** «وسم الكل منفّذًا»: every procedure still pending, of the `areas` given or of all, marked done; logged with who and which. */
    public function complete(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'],
            'areas' => ['nullable', 'array', 'min:1'], 'areas.*' => ['string', 'distinct', Rule::in(array_keys(AuditProcedures::catalogue()))]]);
        $year = (int) $data['year'];
        if ($locked = $this->locked($company, $year, 'procedures')) {
            return $locked;
        }
        $plan = AuditPlan::of($company, $year);
        $marked = AuditProcedures::completePending($plan, $request->user(), $data['areas'] ?? null);
        if ($marked !== []) {
            $this->keep($plan, $request);
            \App\Models\AuditLog::record($company, $year, 'procedures_marked_done', 'audit_plan', $plan->id, null, $marked);
        }
        $p = $this->procedures->build($company, $year);

        return response()->json(['year' => $year, 'marked' => array_sum(array_map('count', $marked)), 'areas' => $p['areas'], 'totals' => $p['totals']]);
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
        return ['area' => collect($this->procedures->build($company, $year)['areas'])->firstWhere('key', $key),
            'exceptions' => Exceptions::ofArea($company, $year, $key)];
    }

    /** The file's exceptions register (خطة 9/10): every yellow departure, its reason, and who approved or refused it. */
    public function exceptions(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $titles = array_map(fn ($a) => ['code' => $a['code'], 'title' => $a['title']], AuditProcedures::catalogue());

        return response()->json(['year' => $year, 'exceptions' => array_map(fn ($e) => $e + ['area_code' => $titles[$e['area']]['code'] ?? null,
            'area_title' => $titles[$e['area']]['title'] ?? $e['area']], Exceptions::of($company, $year)),
            'can_decide' => app(\App\Services\Access\Team::class)->refusal($company, 'reviewed', $request->user()) === null]);
    }

    /** Approves or refuses one exception: by someone else than who asked, able to review the file. */
    public function decideException(Request $request, string $id, int $exception): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(['decision' => ['required', Rule::in(['approved', 'rejected'])], 'note' => ['nullable', 'string', 'max:1000']]);
        $e = EngagementException::withoutGlobalScopes()->where('company_id', $company->id)->find($exception);
        if ($e === null) {
            return $this->notFound();
        }
        if ($data['decision'] === 'rejected' && trim((string) ($data['note'] ?? '')) === '') {
            $this->refuse('note', __('audit_plan.exceptions.errors.note_required'));
        }
        if (($error = Exceptions::decide($company, $e, $data['decision'], $data['note'] ?? null, $request->user())) !== null) {
            $this->refuse('decision', __("audit_plan.exceptions.errors.{$error}"));
        }

        return response()->json(['exception' => Exceptions::present($e->fresh())]);
    }

    private function keep(AuditPlan $plan, Request $request): void
    {
        $plan->updated_by = $request->user()->id;
        $plan->save();
    }
}
