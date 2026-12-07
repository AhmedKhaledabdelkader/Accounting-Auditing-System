<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClassificationRule;
use App\Models\Company;
use App\Models\CompanyCodeGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * «Apply to the group» over the API (the rules page's form, for the React front end): a client's account codes starting
 * with a prefix are classified by a rule (docs/17-classification-rules.md). The client is one of the office's own; one
 * prefix has one rule per client.
 */
class CodeGroupsController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['required', 'uuid'],
            'prefix' => ['required', 'regex:/^\d{1,40}$/'],
            'rule_id' => ['required', 'integer', 'exists:classification_rules,id'],
        ]);
        if (! Company::find($data['company_id'])) {   // the office's own clients only (the model's scope)
            return response()->json(['message' => __('api_engagement.not_found.company')], 404);
        }
        $existing = CompanyCodeGroup::with('rule')->where('company_id', $data['company_id'])->where('prefix', $data['prefix'])->first();
        if ($existing && $existing->rule_id === (int) $data['rule_id']) {
            return response()->json(['message' => __('rules_page.mark_exists'), 'code_group' => self::present($existing)]);
        }
        if ($existing) {
            throw ValidationException::withMessages(['prefix' => __('rules_page.marks.taken', ['rule' => $existing->rule?->name])]);
        }
        $mark = CompanyCodeGroup::create($data);

        return response()->json(['message' => __('rules_page.mark_added'), 'code_group' => self::present($mark->load('rule'))], 201);
    }

    public function destroy(string $mark): JsonResponse
    {
        $found = ctype_digit($mark) ? CompanyCodeGroup::find((int) $mark) : null;
        if (! $found || ! Company::find($found->company_id)) {
            return response()->json(['message' => __('api_engagement.not_found.code_group')], 404);
        }
        $found->delete();

        return response()->json(['message' => __('rules_page.deleted')]);
    }

    private static function present(CompanyCodeGroup $m): array
    {
        return ['id' => $m->id, 'company_id' => $m->company_id, 'prefix' => $m->prefix, 'rule_id' => $m->rule_id, 'rule' => $m->rule?->name];
    }
}
