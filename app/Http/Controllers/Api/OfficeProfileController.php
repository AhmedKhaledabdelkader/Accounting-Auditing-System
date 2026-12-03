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
        $office->update(['profile' => self::profile($data)]);

        return response()->json($this->present($office->fresh()));
    }

    /** The fields (the page's and the API's). */
    public static function rules(): array
    {
        return ['firm_name' => ['nullable', 'string', 'max:255'], 'firm_title' => ['nullable', 'string', 'max:255'],
            'license' => ['nullable', 'string', 'max:60'], 'city' => ['nullable', 'string', 'max:80'],
            'address' => ['nullable', 'string', 'max:500'], 'email' => ['nullable', 'email', 'max:255'], 'phone' => ['nullable', 'string', 'max:60'],
            'partners' => ['nullable', 'array', 'max:20'], 'partners.*.name' => ['nullable', 'string', 'max:255'], 'partners.*.license' => ['nullable', 'string', 'max:60'],
            // BK-13: a small office lets one person sign a step as preparer and reviewer; every such sign-off is recorded.
            'single_person_signoff' => ['nullable', 'boolean']];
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

        return ['office_id' => $office->id, 'profile' => $profile, 'document' => $office->documentProfile()];
    }
}
