<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\AuditPlanController as Page;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Services\Audit\Materiality;
use App\Services\Engagement\MaterialityVersions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 6. The materiality of a client's year over the API (ISA 320): the working paper (the measures, each basis's percentage and
 * materiality, the choice, the performance and trivial levels, the significant lines), the accountant's choice saved, and
 * its approval as a new version — never changed after, a change is the next version with its reason.
 */
class MaterialityController extends Controller
{
    use ClientYear;

    public function __construct(private readonly Materiality $materiality) {}

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $request->validate(['source' => ['nullable', Rule::in(Materiality::SOURCES)]]);
        $year = $this->yearOf($request, $company);

        return $this->locked($company, $year, 'materiality') ?? response()->json($this->paper($company, $year, $request->query('source')));
    }

    public function save(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = Page::materialityInput($request);
        $this->materiality->save($company, $data['year'], $data['choice'], $request->user()->id);

        return response()->json($this->paper($company, $data['year']));
    }

    /** The working paper approved as the year's next version (its rationale required; a change after the first says why). */
    public function approve(Request $request, string $id, MaterialityVersions $versions): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate(Page::approveRules());
        $made = $versions->approve($company, (int) $data['year'], $request->user(), $data['rationale'] ?? null, $data['change_reason'] ?? null,
            (array) ($data['specific'] ?? []), $data['stage'] ?? 'planning');
        if (is_string($made)) {
            $this->refuse('approve', __("engagement.materiality.errors.{$made}"));
        }

        return response()->json(self::version($made->fresh()), 201);
    }

    private function paper(Company $company, int $year, ?string $source = null): array
    {
        $m = $this->materiality->build($company, $year, $source);

        return ['year' => $year, 'materiality' => self::present($m),
            'versions' => MaterialityVersions::of($company, $year)->map(fn ($v) => self::version($v))->values()->all()];
    }

    /** The working paper without its models: the report's and the run's ids instead. */
    public static function present(array $m): array
    {
        return ['report_id' => $m['report']?->id, 'run_id' => $m['run']?->id] + array_diff_key($m, array_flip(['report', 'run']));
    }

    public static function version(MaterialityVersion $v): array
    {
        return ['id' => $v->id, 'version' => $v->version, 'stage' => $v->stage, 'status' => $v->status, 'benchmark' => $v->benchmark, 'benchmark_amount' => $v->benchmark_amount,
            'pct' => $v->pct, 'overall' => $v->overall, 'performance_pct' => $v->performance_pct, 'performance' => $v->performance, 'trivial_pct' => $v->trivial_pct,
            'trivial' => $v->trivial, 'rationale' => $v->rationale, 'change_reason' => $v->change_reason, 'specific' => array_values((array) ($v->specific ?? [])),
            'choice' => $v->choice, 'approved_name' => $v->approved_name, 'approved_at' => $v->approved_at?->toIso8601String()];
    }
}
