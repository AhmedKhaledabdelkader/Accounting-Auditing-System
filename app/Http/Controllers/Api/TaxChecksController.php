<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * 2026-12-09 (feature 5): a client year's tax checks (VAT reconciliation, withholding tax, transfer pricing checklist).
 * The front end computes the differences; this keeps what the auditor entered, with who saved it and when.
 */
class TaxChecksController extends Controller
{
    use ClientYear;

    public const KINDS = ['vat', 'wht', 'tp'];

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return response()->json($this->present($company->id, $year));
    }

    public function save(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        $data = $request->validate(['kind' => ['required', Rule::in(self::KINDS)], 'data' => ['required', 'array']]);
        $json = json_encode($data['data'], JSON_UNESCAPED_UNICODE);
        if (strlen($json) > 200_000) {
            $this->refuse('data', 'Too large');
        }
        DB::table('tax_checks')->updateOrInsert(['company_id' => $company->id, 'year' => $year, 'kind' => $data['kind']],
            ['office_id' => $request->user()->office_id, 'data' => $json, 'updated_by' => $request->user()->id, 'updated_name' => $request->user()->name,
                'updated_at' => now(), 'created_at' => now()]);

        return response()->json($this->present($company->id, $year));
    }

    private function present(string $companyId, int $year): array
    {
        $rows = DB::table('tax_checks')->where('company_id', $companyId)->where('year', $year)->get()->keyBy('kind');
        $out = ['year' => $year];
        foreach (self::KINDS as $k) {
            $r = $rows->get($k);
            $out[$k] = $r ? ['data' => json_decode($r->data, true), 'by' => $r->updated_name, 'at' => (string) $r->updated_at] : null;
        }

        return $out;
    }
}
