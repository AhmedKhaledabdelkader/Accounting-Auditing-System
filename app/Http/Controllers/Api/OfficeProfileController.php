<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Office;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's office's own details over the API, as its letters and auditor's reports print them: the firm's
 * name and title, its licence, city, address, email, phone, and the partners who sign (name, licence). `profile` is what
 * was saved; `document` the same with the defaults the documents use.
 */
class OfficeProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        if (($office = Office::find($request->user()->office_id)) === null) {
            return response()->json(['message' => __('api_engagement.not_found.office')], 404);
        }

        return response()->json($this->present($office));
    }

    /** The details as a whole: a field left out is cleared; a partner without a name is dropped. */
    public function update(Request $request): JsonResponse
    {
        if (($office = Office::find($request->user()->office_id)) === null) {
            return response()->json(['message' => __('api_engagement.not_found.office')], 404);
        }
        $data = $request->validate(self::rules());
        // The office's extra procedures are kept on their own page (procedures()): not cleared by the details' form.
        $office->update(['profile' => self::profile($data) + array_intersect_key((array) ($office->profile ?? []), ['extra_procedures' => true])]);

        return response()->json($this->present($office->fresh()));
    }

    /**
     * خطة 9/10 (البند 8): the office's extra procedures, added to every file's audit program on their area (a light
     * customisation on top of the methodology: the program's own procedures stay).
     */
    public function procedures(Request $request): JsonResponse
    {
        if (($office = Office::find($request->user()->office_id)) === null) {
            return response()->json(['message' => __('api_engagement.not_found.office')], 404);
        }
        $areas = array_map(fn ($a) => ['code' => $a['code'], 'title' => $a['title']], \App\Services\Audit\AuditProcedures::catalogue());

        return response()->json(['items' => array_values((array) ($office->profile['extra_procedures'] ?? [])), 'areas' => $areas,
            'types' => config('audit_procedures.types'), 'assertions' => config('audit_procedures.assertions')]);
    }

    public function saveProcedures(Request $request): JsonResponse
    {
        if (($office = Office::find($request->user()->office_id)) === null) {
            return response()->json(['message' => __('api_engagement.not_found.office')], 404);
        }
        $data = $request->validate(['items' => ['present', 'array', 'max:100'],
            'items.*.area' => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Services\Audit\AuditProcedures::catalogue()))],
            'items.*.text' => ['required', 'string', 'max:1000'], 'items.*.type' => ['nullable', \Illuminate\Validation\Rule::in(config('audit_procedures.types'))],
            'items.*.assertions' => ['nullable', 'array'], 'items.*.assertions.*' => [\Illuminate\Validation\Rule::in(config('audit_procedures.assertions'))]]);
        $items = array_map(fn ($i) => ['area' => $i['area'], 'text' => trim($i['text']), 'type' => $i['type'] ?? 'detail', 'assertions' => array_values($i['assertions'] ?? [])], $data['items']);
        $office->update(['profile' => ['extra_procedures' => $items] + (array) ($office->profile ?? [])]);
        \App\Models\AuditLog::record(null, null, 'office_procedures', 'office', $office->id, null, ['count' => count($items)]);

        return $this->procedures($request);
    }

    /** The fields (the page's and the API's). */
    public static function rules(): array
    {
        return ['firm_name' => ['nullable', 'string', 'max:255'], 'firm_title' => ['nullable', 'string', 'max:255'],
            'license' => ['nullable', 'string', 'max:60'], 'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:500'], 'email' => ['nullable', 'email', 'max:255'], 'phone' => ['nullable', 'string', 'max:60'],
            'partners' => ['nullable', 'array', 'max:20'], 'partners.*.name' => ['nullable', 'string', 'max:255'], 'partners.*.license' => ['nullable', 'string', 'max:60'],
            // BK-13: a small office lets one person sign a step as preparer and reviewer; every such sign-off is recorded.
            'single_person_signoff' => ['nullable', 'boolean'],
            // 29 ديسمبر 2026: خطوة «ملف قوائم لوزارة التجارة» في ملفات المكتب (الافتراضي: ظاهرة).
            'qawaem_step' => ['nullable', 'boolean']];
    }

    /** The profile kept from the validated fields: trimmed, the partners without a name dropped. */
    public static function profile(array $data): array
    {
        $profile = [];
        foreach (Office::PROFILE_FIELDS as $f) {
            $profile[$f] = trim((string) ($data[$f] ?? ''));
        }
        $profile['partners'] = array_values(array_filter(array_map(fn ($p) => ['name' => trim((string) ($p['name'] ?? '')), 'license' => trim((string) ($p['license'] ?? ''))],
            (array) ($data['partners'] ?? [])), fn ($p) => $p['name'] !== ''));
        $profile['single_person_signoff'] = filter_var($data['single_person_signoff'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $profile['qawaem_step'] = filter_var($data['qawaem_step'] ?? true, FILTER_VALIDATE_BOOLEAN);

        return $profile;
    }

    private function present(Office $office): array
    {
        $saved = (array) ($office->profile ?? []);
        $profile = [];
        foreach (Office::PROFILE_FIELDS as $f) {
            $profile[$f] = (string) ($saved[$f] ?? '');
        }
        $profile['partners'] = array_values((array) ($saved['partners'] ?? []));
        $profile['single_person_signoff'] = (bool) ($saved['single_person_signoff'] ?? false);
        $profile['qawaem_step'] = ($saved['qawaem_step'] ?? true) !== false;

        return ['office_id' => $office->id, 'profile' => $profile, 'document' => $office->documentProfile()];
    }
}
