<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\LettersController;
use App\Models\AuditLog;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Services\Documents\AuditorReport;
use App\Services\Documents\AuditorReportEn;
use App\Services\Documents\EngagementFacts;
use App\Services\Documents\RepresentationLetter;
use App\Services\Engagement\Misstatements;
use App\Services\Statements\PriorPdf\Llm;
use App\Support\Llm\ToolCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Phase 4 (2026-12-27): the report documents of a client year beside the Arabic auditor's report: the auditor's report in
 * English and management's representation letter (ISA 580) in Arabic and English. What they need beyond the release is kept
 * in document_texts; the AI can translate the auditor's Arabic paragraphs into English (a draft the auditor reviews).
 */
class ReportDocumentsController extends Controller
{
    use ClientYear;

    public const DOCS = ['auditor_report_en', 'representation'];

    public function show(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return response()->json($this->state($company, $year));
    }

    public function save(Request $request, string $id, string $doc): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (! in_array($doc, self::DOCS, true)) {
            return $this->notFound(__('api_engagement.not_found.step'));
        }
        $year = $this->yearOf($request, $company, true);
        $rules = $doc === 'auditor_report_en'
            ? ['data.company_name' => ['nullable', 'string', 'max:300'], ...array_fill_keys(array_map(fn ($k) => "data.{$k}", AuditorReportEn::FIELDS), ['nullable', 'string', 'max:20000'])]
            : ['data.signatories' => ['nullable', 'array', 'max:4'], 'data.signatories.*.name' => ['nullable', 'string', 'max:200'],
                'data.signatories.*.title_ar' => ['nullable', 'string', 'max:120'], 'data.signatories.*.title_en' => ['nullable', 'string', 'max:120'],
                'data.extra_ar' => ['nullable', 'string', 'max:20000'], 'data.extra_en' => ['nullable', 'string', 'max:20000'],
                'data.date' => ['nullable', 'date_format:Y-m-d'], 'data.office_en' => ['nullable', 'string', 'max:300'], 'data.company_en' => ['nullable', 'string', 'max:300']];
        $data = (array) ($request->validate(['data' => ['required', 'array'], ...$rules])['data'] ?? []);
        $before = self::texts($company, $year, $doc);
        DB::table('document_texts')->updateOrInsert(['company_id' => $company->id, 'year' => $year, 'doc' => $doc], [
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE), 'office_id' => $request->user()->office_id, 'updated_name' => $request->user()->name,
            'updated_at' => now(), 'created_at' => now()]);
        try {
            AuditLog::record($company, $year, 'update', "document_texts.{$doc}", null, $before, $data);
        } catch (Throwable) {
        }

        return response()->json($this->state($company, $year));
    }

    /**
     * The auditor's Arabic paragraphs in English: a draft for the auditor to review, never printed without being saved. Only the
     * paragraphs the auditor wrote are sent (and the entity's name to transliterate when asked).
     */
    public function translate(Request $request, string $id, Llm $llm): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:12'],
            'items.*.key' => ['required', 'string', 'max:40'],
            'items.*.text' => ['required', 'string', 'max:12000'],
        ]);
        $payload = json_encode(['items' => $data['items']], JSON_UNESCAPED_UNICODE);
        $path = storage_path('app/private/report-translate/'.hash('sha256', $payload).'.json');
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $payload);
        set_time_limit(180);
        try {
            $answer = $llm->ask($path, 'report-translate-1', 0, 0, fn () => new ToolCall([['text' => self::RULES]], self::TOOL, $payload, 8000));
        } catch (Throwable $e) {
            report($e);
            $this->refuse('items', app()->getLocale() === 'en' ? 'The translation could not be prepared now. Try again later.' : 'تعذّرت الترجمة الآن. جرّب لاحقًا.');
        }
        $keys = array_column($data['items'], 'key');
        $out = [];
        foreach ((array) ($answer->input['items'] ?? []) as $it) {
            if (in_array($it['key'] ?? null, $keys, true) && is_string($it['text'] ?? null)) {
                $out[$it['key']] = trim($it['text']);
            }
        }

        return response()->json(['translations' => $out]);
    }

    public function reportEn(Request $request, string $id): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $plan = AuditPlan::of($company, $year);
        $name = "Independent Auditor's Report - ".($company->name_en ?: $company->name_ar).' - '.$year.(empty($plan->release['issued_at']) ? ' (draft)' : '').'.docx';

        return $this->docx(app(AuditorReportEn::class)->build(new EngagementFacts($company, $year), self::texts($company, $year, 'auditor_report_en')), $name);
    }

    public function letter(Request $request, string $id): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);
        $lang = $request->query('lang') === 'en' ? 'en' : 'ar';
        $name = $lang === 'en' ? 'Management Representation Letter - '.($company->name_en ?: $company->name_ar).' - '.$year.'.docx' : 'خطاب إفادة الإدارة - '.$company->name_ar.' - '.$year.'.docx';

        return $this->docx(app(RepresentationLetter::class)->build(new EngagementFacts($company, $year), $lang, self::texts($company, $year, 'representation')), $name);
    }

    private function docx(string $bytes, string $name): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => LettersController::disposition(str_replace(['/', chr(92), ':', '*', '?', '"', '<', '>', '|'], '-', $name)),
        ]);
    }

    public static function texts(Company $company, int $year, string $doc): array
    {
        $r = DB::table('document_texts')->where('company_id', $company->id)->where('year', $year)->where('doc', $doc)->first();

        return $r ? (array) (json_decode((string) $r->data, true) ?: []) : [];
    }

    private function state(Company $company, int $year): array
    {
        $facts = new EngagementFacts($company, $year);
        $plan = AuditPlan::of($company, $year);
        $release = (array) ($plan->release ?? []);
        $options = AuditorReport::options($facts, $release, (array) ($plan->completion ?? []));
        $en = self::texts($company, $year, 'auditor_report_en');
        $rep = self::texts($company, $year, 'representation');
        $uncorrected = 0;
        try {
            $uncorrected = count(array_filter(Misstatements::rows($company, $year, $plan, MaterialityVersion::current($company, $year)), fn ($r) => ! $r['corrected']));
        } catch (Throwable) {
        }
        $updated = DB::table('document_texts')->where('company_id', $company->id)->where('year', $year)->get()->keyBy('doc');

        return [
            'year' => $year,
            'opinion' => $options['opinion'],
            'report_date' => $options['report_date'] ?: null,
            'issued' => ! empty($release['issued_at']),
            'company' => ['name_ar' => $company->name_ar, 'name_en' => $company->name_en, 'llc' => $facts->isLlc()],
            'office' => $facts->values()['office_name'],
            // The auditor's paragraphs in Arabic, as the Arabic report prints them (to translate).
            'arabic' => array_map(fn ($k) => (string) ($options[$k] ?? ''), array_combine(array_keys(AuditorReportEn::FIELDS), array_keys(AuditorReportEn::FIELDS))),
            'violations' => $options['violations'],
            'auditor_report_en' => (object) $en,
            'representation' => (object) $rep,
            'missing_en' => AuditorReportEn::missing($facts, $en),
            'uncorrected' => $uncorrected,
            'updated' => collect($updated)->map(fn ($r) => ['name' => $r->updated_name, 'at' => (string) $r->updated_at])->all(),
        ];
    }

    private const TOOL = [
        'name' => 'submit_translations', 'description' => 'English translations of paragraphs of an auditor\'s report.', 'strict' => true,
        'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['items'],
            'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['key', 'text'], 'properties' => ['key' => ['type' => 'string'], 'text' => ['type' => 'string']]]]]],
    ];

    private const RULES = <<<'TXT'
        You translate paragraphs written by an external auditor in Saudi Arabia from Arabic into formal British English for the
        English version of the independent auditor's report or the management representation letter (ISAs as endorsed in the
        Kingdom, SOCPA, IFRS for SMEs). Keep each item's key. Rules:
        - Translate faithfully: same meaning, same facts, every amount, date and note number exactly as written; add nothing.
        - Use the standard wording of the English auditor's report: "the Company", "SAR", "note (5)", "net realisable value",
          "Zakat, Tax and Customs Authority", "Regulations for Companies", "our opinion is not modified in respect of this matter".
        - Keep "xxx" and "......" placeholders as they are.
        - Keep line breaks: one output paragraph per input paragraph.
        - For an item whose key is company_name, give the entity's name in English as commonly transliterated, with its legal
          form ("... Company LLC" only if the Arabic says ذات مسؤولية محدودة).
        TXT;
}
