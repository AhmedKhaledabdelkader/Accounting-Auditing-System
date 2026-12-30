<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\Statements\PriorPdf\Llm;
use App\Support\Llm\ToolCall;

/**
 * 2026-12-27: the analytical procedures (ISA 520) of a client year, at planning and at completion. The front end computes
 * the comparisons, the flags, the relationships and the ratios from the statements; this keeps what the auditor decided
 * and, when concluded, the figures it was done on. Concluding again replaces the snapshot; reopening clears it.
 */
class AnalyticalReviewController extends Controller
{
    use ClientYear;

    public const STAGES = ['planning', 'completion'];

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $rows = DB::table('analytical_reviews')->where('company_id', $company->id)->where('year', $year)->get()->keyBy('stage');

        return response()->json(['year' => $year] + collect(self::STAGES)->mapWithKeys(fn ($s) => [$s => self::present($rows[$s] ?? null)])->all());
    }

    public function save(Request $request, string $id, string $stage): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $this->stage($stage);
        $year = $this->yearOf($request, $company, true);
        $data = $request->validate([
            'data' => ['required', 'array'],
            'conclude' => ['nullable', 'boolean'],
            'reopen' => ['nullable', 'boolean'],
            'snapshot' => ['nullable', 'array'],
        ]);
        if (strlen(json_encode($data['data'])) > 400_000 || strlen(json_encode($data['snapshot'] ?? [])) > 400_000) {
            $this->refuse('data', 'Too large.');
        }
        $values = ['data' => json_encode($data['data'], JSON_UNESCAPED_UNICODE), 'updated_name' => $request->user()->name, 'updated_at' => now(),
            'office_id' => $request->user()->office_id];
        if ($data['conclude'] ?? false) {
            $values += ['snapshot' => json_encode($data['snapshot'] ?? [], JSON_UNESCAPED_UNICODE), 'concluded_at' => now(), 'concluded_name' => $request->user()->name];
        } elseif ($data['reopen'] ?? false) {
            $values += ['snapshot' => null, 'concluded_at' => null, 'concluded_name' => null];
        }
        DB::table('analytical_reviews')->updateOrInsert(['company_id' => $company->id, 'year' => $year, 'stage' => $stage], $values + ['created_at' => now()]);

        return response()->json(['year' => $year, $stage => self::present(DB::table('analytical_reviews')
            ->where('company_id', $company->id)->where('year', $year)->where('stage', $stage)->first())]);
    }

    /**
     * Phase 2: the AI suggests, for the flagged lines and relationships, what could explain each change and which procedures
     * and documents would confirm it. Suggestions only: the auditor writes the explanation and decides (never cleared by the AI).
     * Only labels and amounts are sent (no account or party names).
     */
    public function suggest(Request $request, string $id, Llm $llm): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate([
            'industry' => ['nullable', 'string', 'max:60'],
            'items' => ['required', 'array', 'min:1', 'max:25'],
            'items.*.key' => ['required', 'string', 'max:80'],
            'items.*.label' => ['required', 'string', 'max:200'],
            'items.*.cy' => ['nullable', 'numeric'],
            'items.*.py' => ['nullable', 'numeric'],
            'items.*.pct' => ['nullable', 'numeric'],
        ]);
        $payload = json_encode(['industry' => $data['industry'] ?? null, 'items' => $data['items']], JSON_UNESCAPED_UNICODE);
        $path = storage_path('app/private/analytical-suggest/'.hash('sha256', $payload).'.json');
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $payload);
        set_time_limit(180);
        try {
            $answer = $llm->ask($path, 'analytical-suggest-1', 0, 0, fn () => new ToolCall([['text' => self::RULES]], self::TOOL, $payload, 6000));
        } catch (\Throwable $e) {
            report($e);
            $this->refuse('items', app()->getLocale() === 'en' ? 'The suggestions could not be prepared now. Try again later.' : 'تعذّر تجهيز الاقتراحات الآن. جرّب لاحقًا.');
        }
        $keys = array_column($data['items'], 'key');
        $out = [];
        foreach ((array) ($answer->input['items'] ?? []) as $it) {
            if (in_array($it['key'] ?? null, $keys, true)) {
                $out[$it['key']] = ['causes' => array_slice((array) ($it['causes'] ?? []), 0, 5), 'procedures' => array_slice((array) ($it['procedures'] ?? []), 0, 5),
                    'documents' => array_slice((array) ($it['documents'] ?? []), 0, 5)];
            }
        }

        return response()->json(['suggestions' => $out]);
    }

    private const TOOL = [
        'name' => 'submit_suggestions', 'description' => 'Possible explanations and audit procedures for analytical review differences.', 'strict' => true,
        'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['items'],
            'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['key', 'causes', 'procedures', 'documents'],
                'properties' => [
                    'key' => ['type' => 'string'],
                    'causes' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'procedures' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'documents' => ['type' => 'array', 'items' => ['type' => 'string']],
                ]]]]],
    ];

    private const RULES = <<<'TXT'
        You assist an external auditor in Saudi Arabia (ISA 520, SOCPA / IFRS for SMEs) with analytical procedures. You get the
        statement lines (or relationships between accounts) whose change from last year was flagged, with the current and prior
        amounts in SAR and the change in percent, and sometimes the entity's industry. For each item (keep its key) give, in Arabic,
        short and specific:
        - causes: up to 4 plausible business or accounting reasons for such a change (including error or fraud where relevant);
        - procedures: up to 4 audit procedures that would confirm or rule out those reasons (cut-off, confirmations, vouching,
          recalculation, subsequent receipts or payments, inquiry corroborated by documents…);
        - documents: up to 4 documents to request from the client.
        Never state a cause as a fact and never conclude that a balance is fairly stated: these are suggestions for the auditor.
        TXT;

    private function stage(string $stage): void
    {
        if (! in_array($stage, self::STAGES, true)) {
            abort(response()->json(['message' => __('api_engagement.not_found.step')], 404));
        }
    }

    private static function present(?object $r): ?array
    {
        return $r ? [
            'data' => json_decode((string) $r->data, true) ?: new \stdClass,
            'snapshot' => $r->snapshot ? json_decode($r->snapshot, true) : null,
            'concluded_at' => $r->concluded_at, 'concluded_name' => $r->concluded_name,
            'updated_name' => $r->updated_name, 'updated_at' => (string) $r->updated_at,
        ] : null;
    }
}
