<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\RisksController as Page;
use App\Models\AuditLog;
use App\Models\AuditPlan;
use App\Models\AuditRisk;
use App\Models\Company;
use App\Services\Audit\Materiality;
use App\Services\Engagement\RiskRegister;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * 5. The risk register of a client's year over the API (ISA 315/330): the risks, the suggestions made from the figures,
 * the procedures of each area that answer them, and the significant risks with no test of details yet. The same rules as
 * the page (Portal\RisksController::rules/fields): the rating from likelihood × magnitude, a fraud or high risk significant.
 */
class RisksController extends Controller
{
    use ClientYear;

    public function index(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'risks') ?? response()->json($this->register($company, $year));
    }

    public function suggest(Request $request, string $id, Materiality $materiality): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        $added = RiskRegister::suggest($company, $year, $materiality->build($company, $year), $request->user());

        return response()->json(['added' => $added] + $this->register($company, $year));
    }

    public function store(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(Page::rules());
        $risk = AuditRisk::create(Page::fields($data, $company) + ['office_id' => $company->office_id, 'company_id' => $company->id, 'year' => (int) $data['year'],
            'status' => $data['status'] ?? AuditRisk::ACCEPTED, 'created_by' => $request->user()->id]);
        AuditLog::record($company, (int) $data['year'], 'create', 'risk', $risk->id, null, $risk->only(['area', 'description', 'inherent_rating', 'is_significant']));

        return response()->json(self::present($risk->fresh()), 201);
    }

    /** The whole risk, or only its `status` (accept or dismiss a suggestion as it is). */
    public function update(Request $request, string $id, int $risk): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($r = $this->risk($company, $risk)) === null) {
            return $this->notFound(__('api_engagement.not_found.risk'));
        }
        if ($request->has('status') && ! $request->has('description')) {
            $status = $request->validate(['status' => ['required', Rule::in([AuditRisk::ACCEPTED, AuditRisk::DISMISSED, AuditRisk::SUGGESTED])]])['status'];
            $before = $r->only(['status']);
            $r->update(['status' => $status]);
            AuditLog::record($company, $r->year, 'decide', 'risk', $r->id, $before, ['status' => $status]);

            return response()->json(self::present($r));
        }
        $data = $request->validate(Page::rules());
        $before = $r->only(['area', 'description', 'likelihood', 'magnitude', 'is_significant', 'procedures', 'status']);
        $r->update(Page::fields($data, $company) + ['status' => $data['status'] ?? $r->status]);
        AuditLog::record($company, $r->year, 'update', 'risk', $r->id, $before, $r->only(array_keys($before)));

        return response()->json(self::present($r));
    }

    /** A suggestion is dismissed (so it isn't made again); a risk typed by hand is deleted. */
    public function destroy(Request $request, string $id, int $risk): JsonResponse|Response
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (($r = $this->risk($company, $risk)) === null) {
            return $this->notFound(__('api_engagement.not_found.risk'));
        }
        $r->source !== null ? $r->update(['status' => AuditRisk::DISMISSED]) : $r->delete();
        AuditLog::record($company, $r->year, 'delete', 'risk', $r->id, $r->only(['area', 'description']));

        return response()->noContent();
    }

    /** The year's register: the risks (suggestions first, significant first), the unanswered ones, the areas and their procedures. */
    private function register(Company $company, int $year): array
    {
        $plan = AuditPlan::of($company, $year);
        $risks = AuditRisk::where('company_id', $company->id)->where('year', $year)->orderByRaw("case status when 'suggested' then 0 when 'accepted' then 1 else 2 end")
            ->orderByDesc('is_significant')->orderBy('id')->get();
        $procedures = [];
        foreach (array_keys(RiskRegister::areas()) as $area) {
            $procedures[$area] = array_map(fn ($code, $p) => ['code' => (string) $code, 'text' => $p[0], 'type' => $p[1]], array_keys($p = RiskRegister::procedures($area, $plan)), $p);
        }

        return ['year' => $year, 'risks' => $risks->map(fn ($r) => self::present($r))->values()->all(),
            'unanswered' => array_map(fn ($r) => $r->id, RiskRegister::unanswered($risks->where('status', AuditRisk::ACCEPTED), $plan)),
            'areas' => RiskRegister::areas(), 'procedures' => $procedures];
    }

    private function risk(Company $company, int $id): ?AuditRisk
    {
        $r = AuditRisk::find($id);

        return $r !== null && $r->company_id === $company->id ? $r : null;
    }

    public static function present(AuditRisk $r): array
    {
        return ['id' => $r->id, 'year' => $r->year, 'area' => $r->area, 'level' => $r->level, 'description' => $r->description,
            'assertions' => array_values((array) $r->assertions), 'likelihood' => $r->likelihood, 'magnitude' => $r->magnitude, 'inherent_rating' => $r->inherent_rating,
            'is_significant' => (bool) $r->is_significant, 'is_fraud' => (bool) $r->is_fraud, 'control_reliance' => (bool) $r->control_reliance,
            'status' => $r->status, 'source' => $r->source, 'procedures' => array_values(array_map('strval', (array) $r->procedures)), 'response' => $r->response,
            'created_at' => $r->created_at?->toIso8601String()];
    }
}
