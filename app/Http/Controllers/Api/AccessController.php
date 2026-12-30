<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AccessChange;
use App\Models\Company;
use App\Models\EngagementMember;
use App\Models\Role;
use App\Models\User;
use App\Services\Access\Team;
use App\Support\Access\KeepAnAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * B3 (2026-12-04): the office's users and roles, each file's team, and the log of who changed what.
 *
 * - Users (users.manage): the office's staff (not clients' portal users), approve a sign-up, change a role, disable.
 * - Invite (users.manage): the office code and the sign-up link to send; a new account waits for the admin's approval.
 * - Roles: the permission table (every role × every permission) and each role's sign-off level. Changing a role's
 *   permissions or level is roles.manage (the platform's office: roles are shared by every office).
 * - Team (clients.team to change; clients.view to read): who prepares, reviews and approves a client's file.
 * - Log (users.manage): every change of the above, newest first.
 */
class AccessController extends Controller
{
    public function __construct(private readonly Team $team) {}

    /* ---------- users ---------- */

    public function users(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in([User::PENDING, User::ACTIVE, User::DISABLED])], 'q' => ['nullable', 'string', 'max:100']]);
        $users = $this->staff($request)->with(['role', 'requestedRole'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('username', 'like', "%{$s}%")->orWhere('email', 'like', "%{$s}%")))
            ->orderByRaw("case status when 'pending' then 0 when 'active' then 1 else 2 end")->orderBy('name')->get();
        $files = EngagementMember::withoutGlobalScopes()->whereIn('user_id', $users->pluck('id'))->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');

        return response()->json([
            'users' => $users->map(fn (User $u) => self::present($u, (int) ($files[$u->id] ?? 0)))->values()->all(),
            'counts' => ['pending' => $users->where('status', User::PENDING)->count(), 'active' => $users->where('status', User::ACTIVE)->count(),
                'disabled' => $users->where('status', User::DISABLED)->count()],
        ]);
    }

    /** Role and status in one save (approving a sign-up = status active with a role). Logged. */
    public function updateUser(Request $request, int $id): JsonResponse
    {
        $user = $this->staff($request)->with('role')->find($id);
        if ($user === null) {
            return response()->json(['message' => __('access.not_found')], 404);
        }
        $data = $request->validate([
            'role_id' => ['nullable', 'integer', Rule::exists('roles', 'id')->where('is_client', 0)],
            'status' => ['required', Rule::in([User::PENDING, User::ACTIVE, User::DISABLED])],
        ]);
        $data['role_id'] ??= $user->role_id;
        OfficeDashboardController::mayTouch($request->user(), $user, 'status');
        OfficeDashboardController::mayGive($request->user(), Role::find($data['role_id']));
        if ($data['status'] === User::ACTIVE && $user->status !== User::ACTIVE && ($full = $user->office?->noRoomFor('users'))) {
            throw ValidationException::withMessages(['status' => $full]);
        }
        if ($data['status'] === User::ACTIVE && ! $data['role_id']) {
            throw ValidationException::withMessages(['role_id' => __('access.role_required')]);
        }
        if ($user->is($request->user()) && ($data['status'] !== User::ACTIVE || ! Role::find($data['role_id'])?->is_admin)) {
            throw ValidationException::withMessages(['status' => __('access.self')]);
        }
        $before = ['role' => $user->role?->name(), 'status' => $user->status];
        KeepAnAdmin::run(fn () => $user->update($data), __('access.last_admin'), $user->office_id);
        $user->load('role');
        $after = ['role' => $user->role?->name(), 'status' => $user->status];
        if ($before !== $after) {
            AccessChange::record('user', $user->id, $user->name, 'user_changed', $before, $after);
        }
        if ($user->status !== User::ACTIVE) {
            $user->signOutEverywhere();
        }

        return response()->json(['message' => __('access.saved'), 'user' => self::present($user, EngagementMember::withoutGlobalScopes()->where('user_id', $user->id)->count())]);
    }

    /** The office code and the sign-up link to send to a new member (they join pending, the admin approves). */
    public function invite(Request $request): JsonResponse
    {
        $office = $request->user()->office;
        $url = rtrim((string) config('app.frontend_url'), '/').'/register?office='.urlencode((string) $office?->code);

        return response()->json([
            'office' => ['id' => $office?->id, 'code' => $office?->code, 'name' => $office?->name_ar],
            'signup_url' => $url,
            'message' => __('access.invite', ['office' => (string) $office?->name_ar, 'url' => $url, 'code' => (string) $office?->code]),
            'roles' => Role::where('open_for_signup', true)->where('is_admin', false)->where('is_client', false)->orderBy('id')->get()
                ->map(fn (Role $r) => ['id' => $r->id, 'name' => $r->name(), 'sign_level' => $r->sign_level])->values()->all(),
        ]);
    }

    /* ---------- roles: the permission table ---------- */

    public function roles(Request $request): JsonResponse
    {
        // The counts are the office's own; the platform's, which manages the roles, counts every office's users.
        $all = $request->user()->hasPermission('roles.manage');
        $roles = Role::forOffice($request->user()->office)->withCount(['users' => fn ($q) => $all ? $q : $q->where('office_id', $request->user()->office_id)])->get();
        $groups = [];
        foreach (config('permissions') as $group => $keys) {
            $groups[] = ['key' => $group, 'name' => __("permissions.groups.{$group}"),
                'permissions' => array_map(fn ($k) => ['key' => $k, 'name' => __('permissions.keys.'.$k)], $keys)];
        }

        return response()->json([
            'can_edit' => $request->user()->hasPermission('roles.manage'),
            'levels' => array_map(fn ($l) => ['key' => $l, 'name' => __("access.levels.{$l}")], Team::LEVELS),
            'groups' => $groups,
            'roles' => $roles->map(fn (Role $r) => [
                'id' => $r->id, 'name' => $r->name(), 'name_ar' => $r->name_ar, 'name_en' => $r->name_en, 'is_admin' => (bool) $r->is_admin,
                'open_for_signup' => (bool) $r->open_for_signup, 'sign_level' => $r->sign_level, 'sign_level_name' => $r->levelName(),
                'users_count' => (int) $r->users_count, 'permissions' => $r->permissions(),
            ])->values()->all(),
        ]);
    }

    /** A role's permissions and sign-off level (roles.manage: roles are shared by every office). Logged. */
    public function updateRole(Request $request, int $id): JsonResponse
    {
        $role = Role::where('is_client', false)->find($id);
        if ($role === null) {
            return response()->json(['message' => __('access.role_not_found')], 404);
        }
        $data = $request->validate([
            'permissions' => ['present', 'array'], 'permissions.*' => ['string', Rule::in(Role::catalogue())],
            'sign_level' => ['nullable', Rule::in(Team::LEVELS)],
        ]);
        $before = ['permissions' => $role->permissions(), 'sign_level' => $role->sign_level];
        DB::transaction(function () use ($role, $data) {
            $role->update(['sign_level' => $data['sign_level'] ?? null]);
            if (! $role->is_admin) {
                $role->syncPermissions($data['permissions']);
            }
        });
        $role->refresh();
        $after = ['permissions' => $role->permissions(), 'sign_level' => $role->sign_level];
        if ($before !== $after) {
            AccessChange::record('role', $role->id, $role->name(), 'role_changed',
                ['removed' => array_values(array_diff($before['permissions'], $after['permissions'])), 'sign_level' => $before['sign_level']],
                ['added' => array_values(array_diff($after['permissions'], $before['permissions'])), 'sign_level' => $after['sign_level']]);
        }

        return response()->json(['message' => __('access.role_saved'), 'role' => ['id' => $role->id, 'sign_level' => $role->sign_level, 'permissions' => $role->permissions()]]);
    }

    /* ---------- the permission-change log ---------- */

    public function log(Request $request): JsonResponse
    {
        $data = $request->validate(['subject' => ['nullable', Rule::in(['user', 'role', 'team', 'office'])], 'company_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'between:1,100']]);
        // Role changes are shared by every office: each office sees them.
        $page = AccessChange::withoutGlobalScopes()->where(fn ($q) => $q->where('office_id', $request->user()->office_id)->orWhere('subject', 'role'))
            ->when($data['subject'] ?? null, fn ($q, $s) => $q->where('subject', $s))
            ->when($data['company_id'] ?? null, fn ($q, $c) => $q->where('company_id', $c))
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 50));

        return response()->json($page->through(fn (AccessChange $c) => [
            'id' => $c->id, 'at' => $c->created_at?->toIso8601String(), 'by' => $c->actor_name, 'subject' => $c->subject, 'subject_id' => $c->subject_id,
            'subject_name' => $c->subject_name, 'company_id' => $c->company_id, 'action' => $c->action, 'action_name' => __("access.actions.{$c->action}"),
            'before' => $c->before, 'after' => $c->after,
        ]));
    }

    /* ---------- a file's team ---------- */

    public function team(Request $request, string $id): JsonResponse
    {
        if (($company = Company::find($id)) === null) {
            return response()->json(['message' => __('api_engagement.not_found.company')], 404);
        }

        return response()->json($this->teamOf($request, $company));
    }

    /** Replaces the file's team: members are the office's active staff, each in a team role their own role allows. */
    public function updateTeam(Request $request, string $id): JsonResponse
    {
        if (($company = Company::find($id)) === null) {
            return response()->json(['message' => __('api_engagement.not_found.company')], 404);
        }
        $data = $request->validate([
            'members' => ['present', 'array', 'max:30'],
            'members.*.user_id' => ['required', 'integer', 'distinct'],
            'members.*.team_role' => ['nullable', Rule::in(EngagementMember::ROLES)],
            'members.*.position' => ['nullable', 'string', 'max:8'],
        ]);
        // 2026-12-27: a member is placed by the office's position; their team role follows the position's kind.
        $positions = collect(\App\Services\Access\SignChain::positions($company->office_id))->keyBy('key');
        foreach ($data['members'] as $i => $m) {
            if (! empty($m['position'])) {
                if (! $positions->has($m['position'])) {
                    throw ValidationException::withMessages(["members.{$i}.position" => __('validation.in', ['attribute' => 'position'])]);
                }
                $data['members'][$i]['team_role'] = \App\Services\Access\SignChain::TEAM_ROLE[$positions[$m['position']]['kind']];
            } elseif (empty($m['team_role'])) {
                throw ValidationException::withMessages(["members.{$i}.position" => __('validation.required', ['attribute' => 'position'])]);
            }
        }
        $staff = $this->staff($request)->where('status', User::ACTIVE)->with('role')->whereIn('id', array_column($data['members'], 'user_id'))->get()->keyBy('id');
        $errors = [];
        foreach ($data['members'] as $i => $m) {
            $user = $staff[$m['user_id']] ?? null;
            if ($user === null) {
                $errors["members.{$i}.user_id"] = __('access.member_not_staff');

                continue;
            }
            // A role with a sign-off level can't sit higher on the team than it may sign (an auditor isn't a file's partner).
            $level = $user->role?->sign_level;
            $needs = Team::SIGN_RANK[Team::TEAM_SIGNS[$m['team_role']]];
            if (! $user->isAdmin() && $level !== null && $needs > Team::SIGN_RANK[$level]) {
                $errors["members.{$i}.team_role"] = __('access.member_level', ['name' => $user->name, 'team_role' => __("access.team_roles.{$m['team_role']}")]);
            }
        }
        if ($data['members'] !== [] && ! in_array('preparer', array_column($data['members'], 'team_role'), true)) {
            $errors['members'] = __('access.team_needs_preparer');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $this->team->replace($company, $data['members'], $request->user());

        return response()->json(['message' => __('access.team_saved')] + $this->teamOf($request, $company));
    }

    private function teamOf(Request $request, Company $company): array
    {
        $members = $this->team->present($company);
        $mine = collect($members)->firstWhere('user_id', $request->user()->id);

        return [
            'company_id' => $company->id,
            'members' => $members,
            // A file without a team is signed by role only (as before B3).
            'enforced' => $members !== [],
            'my_team_role' => $mine['team_role'] ?? null,
            'my_position' => $mine['position_title'] ?? null,
            // The office's positions, in order (2026-12-27): what a member can be on the file.
            'positions' => \App\Services\Access\SignChain::positions($company->office_id),
            'can_edit' => $request->user()->hasPermission('clients.team'),
            // Who can be added: the office's active staff, with what their role allows.
            'candidates' => $this->staff($request)->where('status', User::ACTIVE)->with('role')->orderBy('name')->get()->map(fn (User $u) => [
                'user_id' => $u->id, 'name' => $u->name, 'role' => $u->role?->name(), 'sign_level' => $u->role?->sign_level, 'is_admin' => $u->isAdmin(),
            ])->values()->all(),
        ];
    }

    /** A member of the office's staff, as the lists show them. */
    public static function present(User $u, int $files): array
    {
        return [
            'id' => $u->id, 'name' => $u->name, 'username' => $u->username, 'email' => $u->email, 'status' => $u->status,
            'status_name' => __("access.statuses.{$u->status}"),
            'role' => $u->role ? ['id' => $u->role->id, 'name' => $u->role->name(), 'is_admin' => (bool) $u->role->is_admin, 'sign_level' => $u->role->sign_level] : null,
            'requested_role' => $u->requestedRole ? ['id' => $u->requestedRole->id, 'name' => $u->requestedRole->name()] : null,
            'files' => $files,
            'created_at' => $u->created_at?->toIso8601String(),
        ];
    }

    /** The office's own staff: a client's portal user is managed from the client's page. */
    private function staff(Request $request)
    {
        return User::where('office_id', $request->user()->office_id)->whereNull('company_id');
    }
}
