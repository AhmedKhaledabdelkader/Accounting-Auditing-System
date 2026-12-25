<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccessChange;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\EngagementMember;
use App\Models\MailAccount;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\OfficeAccounts;
use App\Services\Portal\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * The dashboard of an accounting office's owner (2026-12-24; `users.manage`): the employees with their Gmail and the
 * companies assigned to each, the companies with their team, the client's login and how far its documents are; add an
 * employee, give one a new password, link their Gmail; and whether an employee sees only what is assigned to them. Adding
 * a company, its team and the client's login are POST /companies, PUT /clients/{id}/team and PUT /clients/{id}/access.
 */
class OfficeDashboardController extends Controller
{
    public function __construct(private readonly OfficeAccounts $accounts) {}

    public function overview(Request $request): JsonResponse
    {
        if (($office = $request->user()->office) === null) {
            return $this->notFound('api_engagement.not_found.office');
        }
        $staff = $this->staff($request)->with(['role', 'requestedRole'])
            ->orderByRaw("case status when 'pending' then 0 when 'active' then 1 else 2 end")->orderBy('name')->get();
        $companies = Company::orderByDesc('updated_at')->orderBy('id')->get();
        $members = EngagementMember::whereIn('company_id', $companies->pluck('id'))->get();
        $names = $staff->pluck('name', 'id');
        $companyNames = $companies->mapWithKeys(fn (Company $c) => [$c->id => $c->name_ar]);
        $mail = MailAccount::whereIn('user_id', $staff->pluck('id'))->get()->keyBy('user_id');
        $logins = User::whereIn('company_id', $companies->pluck('id'))->get()->keyBy('company_id');
        $requests = DocumentRequest::get(['id', 'company_id', 'year', 'status'])->groupBy('company_id');
        $byCompany = $members->groupBy('company_id');
        $byUser = $members->groupBy('user_id');

        $rows = $companies->map(function (Company $c) use ($byCompany, $names, $logins, $requests) {
            $all = $requests[$c->id] ?? collect();
            $progress = Workspace::progress($all->where('year', $all->max('year')));
            $login = $logins[$c->id] ?? null;

            return ['id' => $c->id, 'name' => $c->clientName(), 'name_ar' => $c->name_ar, 'cr_number' => $c->cr_number, 'city' => $c->city, 'client_email' => $c->client_email,
                'team' => ($byCompany[$c->id] ?? collect())->filter(fn ($m) => isset($names[$m->user_id]))
                    ->map(fn ($m) => ['user_id' => $m->user_id, 'name' => $names[$m->user_id], 'team_role' => $m->team_role])->values()->all(),
                'login' => $login ? ['username' => $login->username, 'active' => $login->status === User::ACTIVE] : null,
                'progress' => $progress['total'] ? ['done' => $progress['done'], 'total' => $progress['total'], 'percent' => $progress['percent']] : null,
                'to_review' => $progress['by'][DocumentRequest::UPLOADED], 'updated_at' => $c->updated_at?->toIso8601String()];
        })->values();

        return response()->json([
            'office' => ['id' => $office->id, 'code' => $office->code, 'name' => $office->name_ar, 'email' => $office->email, 'country' => $office->country,
                'access_until' => $office->is_platform ? null : $office->access_until?->format('Y-m-d'), 'days_left' => $office->daysLeft(), 'max_users' => $office->max_users,
                'max_companies' => $office->max_companies, 'assigned_only' => $office->assigned_only],
            'totals' => ['staff' => $staff->where('status', User::ACTIVE)->count(), 'pending' => $staff->where('status', User::PENDING)->count(), 'companies' => $rows->count(),
                'unassigned' => $rows->where('team', [])->count(), 'no_login' => $rows->whereNull('login')->count(), 'to_review' => $rows->sum('to_review')],
            'staff' => $staff->map(fn (User $u) => $this->employee($u, $mail[$u->id] ?? null, ($byUser[$u->id] ?? collect())
                ->map(fn ($m) => ['id' => $m->company_id, 'name' => $companyNames[$m->company_id], 'team_role' => $m->team_role])->values()->all()))->all(),
            'companies' => $rows->all(),
            'roles' => Role::forOffice($office)->get()->map(fn (Role $r) => ['id' => $r->id, 'name' => $r->name(), 'is_admin' => $r->is_admin, 'sign_level' => $r->sign_level])->all(),
        ]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        if (($office = $request->user()->office) === null) {
            return $this->notFound('api_engagement.not_found.office');
        }
        $this->clean($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', User::USERNAME_RULE, Rule::unique('users', 'username')],
            'password' => ['required', Password::min(8)->letters()->numbers()],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')->where('is_client', 0)],
            'email' => ['nullable', 'required_with:app_password', 'email:filter', 'max:190'],
            'app_password' => ['nullable', self::appPassword()],
        ]);
        self::mayGive($request->user(), Role::find($data['role_id']));
        ['user' => $user, 'mail' => $mail] = $this->accounts->createEmployee($office, $data);

        return response()->json(['message' => __('access.user_created'), 'user' => $this->employee($user->load('role'), MailAccount::where('user_id', $user->id)->first(), []), 'mail' => $mail], 201);
    }

    public function password(Request $request, int $id): JsonResponse
    {
        if (($user = $this->staff($request)->with('role')->find($id)) === null) {
            return $this->notFound('access.not_found');
        }
        self::mayTouch($request->user(), $user, 'password');
        $data = $request->validate(['password' => ['required', Password::min(8)->letters()->numbers()]]);
        $this->accounts->setPassword($user, $data['password']);

        return response()->json(['message' => __('access.password_set')]);
    }

    /** The employee's Gmail and its app password (never the Gmail's own), tested at once. */
    public function mailbox(Request $request, int $id): JsonResponse
    {
        if (($user = $this->staff($request)->with('role')->find($id)) === null) {
            return $this->notFound('access.not_found');
        }
        self::mayTouch($request->user(), $user, 'email');
        $this->clean($request);
        $data = $request->validate(['email' => ['required', 'email:filter', 'max:190'], 'app_password' => ['required', self::appPassword()]]);

        return response()->json(['message' => __('access.mailbox_saved'), 'mail' => $this->accounts->linkGmail($user, $data['email'], $data['app_password'])]);
    }

    /** Whether the office's employees see only the companies assigned to them. */
    public function settings(Request $request): JsonResponse
    {
        if (($office = $request->user()->office) === null) {
            return $this->notFound('api_engagement.not_found.office');
        }
        $data = $request->validate(['assigned_only' => ['required', 'boolean']]);
        if (! $request->user()->isAdmin()) {
            throw ValidationException::withMessages(['assigned_only' => __('access.admin_only')]);
        }
        $before = $office->assigned_only;
        $office->update($data);
        if ($before !== $office->assigned_only) {
            AccessChange::record('office', $office->id, $office->name_ar, 'assigned_only', ['assigned_only' => $before], ['assigned_only' => $office->assigned_only]);
        }

        return response()->json(['message' => __('access.saved'), 'assigned_only' => $office->assigned_only]);
    }

    /** Only an administrator makes an administrator: users.manage alone doesn't raise anyone (oneself included) above it. */
    public static function mayGive(User $by, ?Role $role): void
    {
        if ($role?->is_admin && ! $by->isAdmin()) {
            throw ValidationException::withMessages(['role_id' => __('access.admin_only')]);
        }
    }

    /** …nor changes an administrator's account. */
    public static function mayTouch(User $by, User $user, string $field): void
    {
        if ($user->role?->is_admin && ! $by->isAdmin()) {
            throw ValidationException::withMessages([$field => __('access.admin_only')]);
        }
    }

    /** A Google app password: 16 letters, shown in groups of four. */
    private static function appPassword(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if (! is_string($value) || ! preg_match('/^[a-z]{16}$/i', preg_replace('/\s+/', '', $value))) {
                $fail(__('access.app_password'));
            }
        };
    }

    private function clean(Request $request): void
    {
        foreach (['username', 'email'] as $f) {
            is_string($request->input($f)) && $request->merge([$f => mb_strtolower(trim($request->input($f))) ?: null]);
        }
    }

    private function employee(User $u, ?MailAccount $mail, array $companies): array
    {
        return AccessController::present($u, count($companies)) + [
            'last_login_at' => $u->last_login_at?->toIso8601String(),
            'mailbox' => $mail ? ['address' => $mail->from_address, 'ok' => $mail->last_test_ok, 'error' => $mail->last_error] : null,
            'companies' => $companies,
        ];
    }

    private function staff(Request $request)
    {
        return User::where('office_id', $request->user()->office_id)->whereNull('company_id');
    }

    private function notFound(string $key): JsonResponse
    {
        return response()->json(['message' => __($key)], 404);
    }
}
