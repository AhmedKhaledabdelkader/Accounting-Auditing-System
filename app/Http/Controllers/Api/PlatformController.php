<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccessChange;
use App\Models\Company;
use App\Models\FinancialReport;
use App\Models\Office;
use App\Models\User;
use App\Services\Access\OfficeAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * The dashboard of the system's owner (2026-12-24; `offices.manage`, the platform's office only): every accounting office
 * with its owner, country, access, limits, size and use; add an office with its owner, change it, switch it off or on, and
 * give an owner a new password. Figures only: no office's clients or files are shown here.
 */
class PlatformController extends Controller
{
    public function __construct(private readonly OfficeAccounts $accounts) {}

    public function overview(): JsonResponse
    {
        $offices = $this->present(Office::orderByDesc('is_platform')->orderByDesc('id')->get());
        $names = array_column($offices, 'name_ar', 'id');
        $stopped = count(array_filter($offices, fn ($o) => $o['status'] !== Office::ACTIVE || $o['expired']));

        return response()->json([
            'totals' => [
                'offices' => count($offices), 'active' => count($offices) - $stopped, 'stopped' => $stopped,
                'expiring' => count(array_filter($offices, fn ($o) => $o['status'] === Office::ACTIVE && ! $o['expired'] && $o['days_left'] !== null && $o['days_left'] <= Office::ENDING_SOON_DAYS)),
                'owners' => array_sum(array_map(fn ($o) => count($o['owners']), $offices)),
                'staff' => array_sum(array_column($offices, 'staff')), 'companies' => array_sum(array_column($offices, 'companies')),
                'reports' => array_sum(array_column($offices, 'reports')), 'ai_cost_month' => round(array_sum(array_column($offices, 'ai_cost_month')), 4),
            ],
            'offices' => $offices,
            'growth' => $this->growth(),
            'activity' => AccessChange::withoutGlobalScopes()->where('subject', 'office')->orderByDesc('id')->limit(40)->get()->map(fn (AccessChange $c) => [
                'id' => $c->id, 'at' => $c->created_at?->toIso8601String(), 'by' => $c->actor_name, 'office' => $names[$c->office_id] ?? null,
                'subject_name' => $c->subject_name, 'action_name' => __("access.actions.{$c->action}"),
            ])->all(),
            'payment_ways' => Office::PAYMENT_WAYS,
            'new_trials' => DB::table('trial_requests')->where('status', 'new')->count(),
        ]);
    }

    /** An office and its owner's account in one go. */
    public function store(Request $request): JsonResponse
    {
        $this->clean($request);
        $data = $request->validate($this->rules(null) + [
            'code' => ['required', Office::CODE_RULE, 'unique:offices,code'],
            'owner_name' => ['required', 'string', 'max:255'], 'owner_username' => ['required', User::USERNAME_RULE, Rule::unique('users', 'username')],
            'owner_password' => ['required', Password::min(8)->letters()->numbers()],
        ], [], ['name_ar' => __('access.office_name')]);
        $office = $this->accounts->createOffice($data);

        return response()->json(['message' => __('access.office_created'), 'office' => $this->present(collect([$office->refresh()]))[0]], 201);
    }

    /** Only the fields sent change; the code never does (the office is known by it). */
    public function update(Request $request, int $id): JsonResponse
    {
        if (($office = Office::find($id)) === null) {
            return $this->notFound();
        }
        $this->clean($request);
        $data = $request->validate($this->rules($office), [], ['name_ar' => __('access.office_name')]);
        $office = $this->accounts->updateOffice($office, $data);

        return response()->json(['message' => __('access.saved'), 'office' => $this->present(collect([$office]))[0]]);
    }

    public function ownerPassword(Request $request, int $id, int $user): JsonResponse
    {
        $owner = $this->owners()->where('office_id', $id)->find($user);
        if ($owner === null) {
            return $this->notFound();
        }
        $data = $request->validate(['password' => ['required', Password::min(8)->letters()->numbers()]]);
        $this->accounts->setPassword($owner, $data['password']);
        AccessChange::record('office', $id, $owner->name, 'owner_password', null, null, null, $id);

        return response()->json(['message' => __('access.password_set')]);
    }

    private function rules(?Office $office): array
    {
        $some = $office ? ['sometimes'] : [];
        $platform = (bool) $office?->is_platform;

        return [
            'name_ar' => [...$some, 'required', 'string', 'max:255'], 'name_en' => [...$some, 'nullable', 'string', 'max:255'],
            'email' => [...$some, $platform ? 'nullable' : 'required', 'email:rfc', 'max:255'], 'phone' => [...$some, 'nullable', 'string', 'max:60', 'regex:/^[0-9+\s\-()]{6,60}$/'],
            'country' => [...$some, 'required', Rule::in(Office::COUNTRIES)],
            'payment_methods' => [...$some, 'nullable', 'array'], 'payment_methods.*' => ['distinct', Rule::in(Office::PAYMENT_WAYS)],
            // The platform's own office is never ended, limited or switched off: its people run the site.
            'access_until' => [...$some, 'nullable', 'date_format:Y-m-d', ...($platform ? ['prohibited'] : [])],
            'max_users' => [...$some, 'nullable', 'integer', 'between:1,100000', ...($platform ? ['prohibited'] : [])],
            'max_companies' => [...$some, 'nullable', 'integer', 'between:1,100000', ...($platform ? ['prohibited'] : [])],
            'notes' => [...$some, 'nullable', 'string', 'max:2000'],
        ] + ($office ? ['status' => ['sometimes', 'required', Rule::in($platform ? [Office::ACTIVE] : [Office::ACTIVE, Office::DISABLED])]] : []);
    }

    /** Lowercase what is stored lowercase, before the uniqueness checks. */
    private function clean(Request $request): void
    {
        foreach (['code', 'email', 'owner_username'] as $f) {
            is_string($request->input($f)) && $request->merge([$f => mb_strtolower(trim($request->input($f))) ?: null]);
        }
    }

    /** The offices' administrators (their owners), not clients. */
    private function owners()
    {
        return User::whereNotNull('office_id')->whereNull('company_id')->whereHas('role', fn ($q) => $q->where('is_admin', true));
    }

    /** The offices as the dashboard shows them, each figure counted for all of them at once. */
    private function present($offices): array
    {
        $ids = $offices->pluck('id');
        $by = fn ($q) => $q->whereIn('office_id', $ids)->groupBy('office_id')->selectRaw('office_id, count(*) as n')->pluck('n', 'office_id');
        $staff = $by(User::whereNull('company_id')->where('status', User::ACTIVE));
        $companies = $by(Company::withoutGlobalScopes());
        $reports = $by(FinancialReport::withoutGlobalScopes());
        $ai = DB::table('ai_usage')->whereIn('office_id', $ids)->where('created_at', '>=', now()->utc()->startOfMonth())->groupBy('office_id')
            ->selectRaw('office_id, sum(cost_usd) as usd')->pluck('usd', 'office_id');
        $seen = User::whereIn('office_id', $ids)->groupBy('office_id')->selectRaw('office_id, max(last_login_at) as at')->toBase()->pluck('at', 'office_id');
        $owners = $this->owners()->whereIn('office_id', $ids)->where('status', User::ACTIVE)->orderBy('id')->get()->groupBy('office_id');

        return $offices->map(fn (Office $o) => [
            'id' => $o->id, 'code' => $o->code, 'name_ar' => $o->name_ar, 'name_en' => $o->name_en, 'email' => $o->email, 'phone' => $o->phone,
            'country' => $o->country, 'status' => $o->status, 'is_platform' => $o->is_platform,
            'access_until' => $o->access_until?->format('Y-m-d'), 'days_left' => $o->daysLeft(), 'expired' => $o->hasExpired(),
            'payment_methods' => array_values($o->payment_methods ?? []), 'max_users' => $o->max_users, 'max_companies' => $o->max_companies, 'notes' => $o->notes,
            'staff' => (int) ($staff[$o->id] ?? 0), 'companies' => (int) ($companies[$o->id] ?? 0), 'reports' => (int) ($reports[$o->id] ?? 0),
            'ai_cost_month' => round((float) ($ai[$o->id] ?? 0), 4),
            'last_seen_at' => ($at = $seen[$o->id] ?? null) ? \Illuminate\Support\Carbon::parse($at)->toIso8601String() : null,
            'created_at' => $o->created_at?->toIso8601String(),
            'owners' => ($owners[$o->id] ?? collect())->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'username' => $u->username, 'email' => $u->email,
                'status' => $u->status, 'last_login_at' => $u->last_login_at?->toIso8601String()])->values()->all(),
        ])->values()->all();
    }

    /** Offices and companies added in each of the last six months, this one included. */
    private function growth(): array
    {
        $from = now()->startOfMonth()->subMonths(5);
        $months = fn ($q) => $q->where('created_at', '>=', $from)->pluck('created_at')->countBy(fn ($d) => \Illuminate\Support\Carbon::parse($d)->format('Y-m'));
        $offices = $months(DB::table('offices'));
        $companies = $months(DB::table('companies'));

        return array_map(function (int $i) use ($from, $offices, $companies) {
            $m = $from->copy()->addMonths($i)->format('Y-m');

            return ['month' => $m, 'offices' => (int) ($offices[$m] ?? 0), 'companies' => (int) ($companies[$m] ?? 0)];
        }, range(0, 5));
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['message' => __('api_engagement.not_found.office')], 404);
    }
}
