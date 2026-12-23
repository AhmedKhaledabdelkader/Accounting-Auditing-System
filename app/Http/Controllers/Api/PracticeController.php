<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * 2026-12-09: the office's practice (features 10 and 2).
 *
 * 10. Continuing professional development and the yearly independence declaration: every member keeps their own; the
 *     office admin / partner sees the whole team's.
 *  2. A client year's time and profitability: every member logs their own hours on a file; the fee, the budget, the
 *     hourly costs and the profitability (cost against fee, over budget, out of scope) are the partner's only.
 */
class PracticeController extends Controller
{
    use ClientYear;

    public const CPD_CATEGORIES = ['technical', 'ethics', 'tax', 'other'];
    public const ROLES = ['preparer', 'reviewer', 'partner'];

    /** The partner (sign level «approved») or the office admin: sees the team's records and the money. */
    public static function isPartner(User $user): bool
    {
        return $user->isAdmin() || $user->role?->sign_level === 'approved';
    }

    private function officeId(Request $request): ?int
    {
        return $request->user()->office_id;
    }

    private function members(Request $request)
    {
        return User::query()->where('office_id', $this->officeId($request))->whereNull('company_id')->orderBy('name')->get(['id', 'name', 'status']);
    }

    // ───── 10. CPD ─────

    public function cpd(Request $request): JsonResponse
    {
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);
        $year = (int) ($data['year'] ?? now()->year);
        $user = $request->user();
        $all = self::isPartner($user);
        $rows = DB::table('cpd_records')->where('office_id', $this->officeId($request))->where('year', $year)
            ->when(! $all, fn ($q) => $q->where('user_id', $user->id))->orderByDesc('date')->get();
        $names = $this->members($request)->pluck('name', 'id');
        $team = $all ? $this->members($request)->map(fn ($m) => [
            'user_id' => $m->id, 'name' => $m->name,
            'hours' => (float) $rows->where('user_id', $m->id)->sum('hours'),
            'ethics' => (float) $rows->where('user_id', $m->id)->where('category', 'ethics')->sum('hours'),
        ])->values() : null;

        return response()->json(['year' => $year, 'can_manage' => $all, 'categories' => self::CPD_CATEGORIES,
            'records' => $rows->map(fn ($r) => ['id' => $r->id, 'user_id' => $r->user_id, 'name' => $names[$r->user_id] ?? null, 'date' => $r->date,
                'title' => $r->title, 'provider' => $r->provider, 'category' => $r->category, 'hours' => (float) $r->hours])->values(),
            'team' => $team]);
    }

    public function storeCpd(Request $request): JsonResponse
    {
        $data = $request->validate(['date' => ['required', 'date'], 'title' => ['required', 'string', 'max:255'], 'provider' => ['nullable', 'string', 'max:255'],
            'category' => ['required', Rule::in(self::CPD_CATEGORIES)], 'hours' => ['required', 'numeric', 'min:0.25', 'max:200']]);
        $date = \Illuminate\Support\Carbon::parse($data['date']);
        DB::table('cpd_records')->insert(['office_id' => $this->officeId($request), 'user_id' => $request->user()->id, 'year' => $date->year,
            'date' => $date->toDateString(), 'title' => $data['title'], 'provider' => $data['provider'] ?? null, 'category' => $data['category'],
            'hours' => $data['hours'], 'created_at' => now(), 'updated_at' => now()]);
        $request->merge(['year' => $date->year]);

        return $this->cpd($request)->setStatusCode(201);   // made: 201, as documented (2026-12-21)
    }

    public function destroyCpd(Request $request, int $id): JsonResponse
    {
        $row = DB::table('cpd_records')->where('office_id', $this->officeId($request))->where('id', $id)->first();
        if (! $row || ((int) $row->user_id !== (int) $request->user()->id && ! self::isPartner($request->user()))) {
            return response()->json(['message' => __('api_engagement.not_found.company')], 404);
        }
        DB::table('cpd_records')->where('id', $id)->delete();
        $request->merge(['year' => $row->year]);

        return $this->cpd($request);
    }

    // ───── 10. The yearly independence declaration ─────

    public function declarations(Request $request): JsonResponse
    {
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);
        $year = (int) ($data['year'] ?? now()->year);
        $user = $request->user();
        $rows = DB::table('annual_declarations')->where('office_id', $this->officeId($request))->where('year', $year)->get()->keyBy('user_id');
        $present = fn ($r) => $r ? ['independent' => (bool) $r->independent, 'threats' => $r->threats, 'safeguards' => $r->safeguards, 'declared_at' => $r->declared_at] : null;

        return response()->json(['year' => $year, 'can_manage' => self::isPartner($user), 'mine' => $present($rows->get($user->id)),
            'team' => self::isPartner($user) ? $this->members($request)->map(fn ($m) => ['user_id' => $m->id, 'name' => $m->name, 'declaration' => $present($rows->get($m->id))])->values() : null]);
    }

    public function declare(Request $request): JsonResponse
    {
        $data = $request->validate(['year' => ['required', 'integer', 'between:2000,2100'], 'independent' => ['required', 'boolean'],
            'threats' => ['nullable', 'required_if:independent,false', 'string', 'max:2000'], 'safeguards' => ['nullable', 'string', 'max:2000']]);
        DB::table('annual_declarations')->updateOrInsert(['user_id' => $request->user()->id, 'year' => $data['year']],
            ['office_id' => $this->officeId($request), 'independent' => $data['independent'], 'threats' => $data['threats'] ?? null,
                'safeguards' => $data['safeguards'] ?? null, 'declared_at' => now(), 'updated_at' => now(), 'created_at' => now()]);

        return $this->declarations($request)->setStatusCode(201);
    }

    // ───── 2. Time on a file ─────

    public function time(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company);

        return response()->json($this->timeOf($request, $company, $year));
    }

    public function storeTime(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        $data = $request->validate(['date' => ['required', 'date'], 'hours' => ['required', 'numeric', 'min:0.25', 'max:24'],
            'step_key' => ['nullable', 'string', 'max:40'], 'note' => ['nullable', 'string', 'max:500'], 'out_of_scope' => ['nullable', 'boolean']]);
        DB::table('time_entries')->insert(['office_id' => $this->officeId($request), 'company_id' => $company->id, 'year' => $year,
            'user_id' => $request->user()->id, 'date' => \Illuminate\Support\Carbon::parse($data['date'])->toDateString(), 'hours' => $data['hours'],
            'step_key' => $data['step_key'] ?? null, 'note' => $data['note'] ?? null, 'out_of_scope' => (bool) ($data['out_of_scope'] ?? false),
            'created_at' => now(), 'updated_at' => now()]);

        return response()->json($this->timeOf($request, $company, $year), 201);
    }

    public function destroyTime(Request $request, string $id, int $entry): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $row = DB::table('time_entries')->where('company_id', $company->id)->where('id', $entry)->first();
        if (! $row || ((int) $row->user_id !== (int) $request->user()->id && ! self::isPartner($request->user()))) {
            return $this->notFound();
        }
        DB::table('time_entries')->where('id', $entry)->delete();

        return response()->json($this->timeOf($request, $company, (int) $row->year));
    }

    /** The fee, budget and hourly costs of a client's year: the partner's only. */
    public function saveFee(Request $request, string $id): JsonResponse
    {
        if (! self::isPartner($request->user())) {
            return response()->json(['message' => __('api_engagement.not_found.company')], 403);
        }
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $year = $this->yearOf($request, $company, true);
        $data = $request->validate(['fee' => ['nullable', 'numeric', 'min:0'], 'budget_hours' => ['nullable', 'numeric', 'min:0'],
            'rates' => ['nullable', 'array'], 'rates.preparer' => ['nullable', 'numeric', 'min:0'], 'rates.reviewer' => ['nullable', 'numeric', 'min:0'],
            'rates.partner' => ['nullable', 'numeric', 'min:0']]);
        DB::table('engagement_fees')->updateOrInsert(['company_id' => $company->id, 'year' => $year],
            ['office_id' => $this->officeId($request), 'fee' => $data['fee'] ?? null, 'budget_hours' => $data['budget_hours'] ?? null,
                'rates' => json_encode(array_intersect_key((array) ($data['rates'] ?? []), array_flip(self::ROLES))), 'updated_by' => $request->user()->id,
                'updated_at' => now(), 'created_at' => now()]);

        return response()->json($this->timeOf($request, $company, $year));
    }

    private function timeOf(Request $request, Company $company, int $year): array
    {
        $user = $request->user();
        $partner = self::isPartner($user);
        $rows = DB::table('time_entries')->where('company_id', $company->id)->where('year', $year)->orderByDesc('date')->orderByDesc('id')->get();
        $names = $this->members($request)->pluck('name', 'id');
        $out = ['year' => $year, 'can_see_money' => $partner,
            'total_hours' => (float) $rows->sum('hours'),
            'mine_hours' => (float) $rows->where('user_id', $user->id)->sum('hours'),
            'entries' => $rows->filter(fn ($r) => $partner || (int) $r->user_id === (int) $user->id)->map(fn ($r) => ['id' => $r->id, 'user_id' => $r->user_id,
                'name' => $names[$r->user_id] ?? null, 'date' => $r->date, 'hours' => (float) $r->hours, 'step_key' => $r->step_key, 'note' => $r->note,
                'out_of_scope' => (bool) $r->out_of_scope])->values()];
        if ($partner) {
            $out['profit'] = self::profit($company->id, $year, $rows);
        }

        return $out;
    }

    /** Cost (each member's hours × their team role's rate on the file) against the fee and the budget. */
    public static function profit(string $companyId, int $year, $rows = null): array
    {
        $rows ??= DB::table('time_entries')->where('company_id', $companyId)->where('year', $year)->get();
        $fee = DB::table('engagement_fees')->where('company_id', $companyId)->where('year', $year)->first();
        $rates = $fee ? (array) json_decode((string) $fee->rates, true) : [];
        $roles = DB::table('engagement_members')->where('company_id', $companyId)->pluck('team_role', 'user_id');
        $cost = 0.0;
        $priced = true;
        $byRole = array_fill_keys(self::ROLES, 0.0);
        foreach ($rows as $r) {
            $role = $roles[$r->user_id] ?? 'preparer';
            $byRole[$role] = ($byRole[$role] ?? 0) + (float) $r->hours;
            if (! isset($rates[$role]) || $rates[$role] === null || $rates[$role] === '') {
                $priced = false;
                continue;
            }
            $cost += (float) $r->hours * (float) $rates[$role];
        }
        $hours = (float) $rows->sum('hours');
        $feeValue = $fee?->fee !== null ? (float) $fee->fee : null;
        $budget = $fee?->budget_hours !== null ? (float) $fee->budget_hours : null;

        return ['fee' => $feeValue, 'budget_hours' => $budget, 'rates' => $rates ?: null, 'hours' => $hours, 'hours_by_role' => $byRole,
            'out_of_scope_hours' => (float) $rows->where('out_of_scope', true)->sum('hours'),
            'cost' => $priced ? round($cost, 2) : null, 'margin' => $priced && $feeValue !== null ? round($feeValue - $cost, 2) : null,
            'margin_pct' => $priced && $feeValue ? round(($feeValue - $cost) / $feeValue * 100, 1) : null,
            'budget_used_pct' => $budget ? round($hours / $budget * 100, 1) : null];
    }

    /** The office's profitability for a year, file by file (partner only). */
    public function profitability(Request $request): JsonResponse
    {
        if (! self::isPartner($request->user())) {
            return response()->json(['message' => __('api_engagement.not_found.company')], 403);
        }
        $data = $request->validate(['year' => ['nullable', 'integer', 'between:2000,2100']]);
        $year = (int) ($data['year'] ?? now()->year);
        $office = $this->officeId($request);
        $keys = DB::table('time_entries')->where('office_id', $office)->where('year', $year)->select('company_id')
            ->union(DB::table('engagement_fees')->where('office_id', $office)->where('year', $year)->select('company_id'))->pluck('company_id')->unique();
        $names = Company::query()->whereIn('id', $keys)->pluck('name_ar', 'id');
        $files = $keys->filter(fn ($k) => isset($names[$k]))->map(fn ($k) => ['company_id' => $k, 'name' => $names[$k], 'year' => $year] + self::profit($k, $year))->values();

        return response()->json(['year' => $year, 'files' => $files]);
    }
}
