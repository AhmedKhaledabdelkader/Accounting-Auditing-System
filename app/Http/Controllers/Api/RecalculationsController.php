<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\WorkingPapers\RecalcGuide;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * «إعادة الاحتساب» in the client's requests (RecalcGuide): each recalculation explained, with the requests it is prepared from, their
 * status and files, and what is missing; the missing requests can be added. Preparing stays on /prepared-papers.
 */
class RecalculationsController extends Controller
{
    public function __construct(private RecalcGuide $guide) {}

    public function index(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->year($request, $company);

        return response()->json(['year' => $year, 'recalculations' => $this->guide->all($company, $year)]);
    }

    public function show(Request $request, string $id, string $key): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->year($request, $company);
        $one = $this->guide->find($company, $year, $key);

        return $one === null ? response()->json(['message' => __('client_file.recalc.unknown')], 404) : response()->json(['year' => $year, 'recalculation' => $one]);
    }

    /** Adds the requests the recalculation needs and the client's list lacks: one (`need`) or all. */
    public function addRequests(Request $request, string $id, string $key): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! isset(config('recalculations.papers')[$key])) {
            return response()->json(['message' => __('client_file.recalc.unknown')], 404);
        }
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'],
            'need' => ['nullable', 'string', Rule::in(array_column((array) config("recalculations.guide.{$key}.needs"), 'key'))]]);
        $added = $this->guide->addMissing($company, (int) $data['year'], $key, $data['need'] ?? null, $request->user());

        return response()->json(['added' => $added, 'message' => trans_choice('client_file.recalc.added', $added, ['count' => $added]),
            'recalculation' => $this->guide->find($company, (int) $data['year'], $key)], $added ? 201 : 200);
    }

    private function year(Request $request, Company $company): int
    {
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);

        return (int) ($data['year'] ?? 0) ?: ($company->periodYear() ?? now()->year - 1);
    }

    private function company(string $id): ?Company
    {
        return Str::isUuid($id) ? Company::find($id) : null;
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => __('api_engagement.not_found.company')], 404);
    }
}
