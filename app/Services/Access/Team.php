<?php

namespace App\Services\Access;

use App\Models\AccessChange;
use App\Models\Company;
use App\Models\EngagementMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * B3 (2026-12-04): who signs what on a client's file.
 *
 * Ranks: المراجع (prepared) → مدير المراجعة (reviewed) → الشريك (approved). A role's `sign_level` caps the sign-offs its
 * users give; a file's team member signs up to their team role. A file without a team is signed as before (by role only),
 * and an administrator is never stopped by either. The quality reviewer (eqr) is outside the team by definition: their
 * role is checked, not the team.
 */
class Team
{
    /** Sign-off role → rank. */
    public const SIGN_RANK = ['prepared' => 1, 'reviewed' => 2, 'approved' => 3, 'eqr' => 3];

    /** Team role → the highest sign-off it gives. */
    public const TEAM_SIGNS = ['preparer' => 'prepared', 'reviewer' => 'reviewed', 'partner' => 'approved'];

    /** Role sign_level values, lowest first. */
    public const LEVELS = ['prepared', 'reviewed', 'approved'];

    /** Why this user may not give this sign-off on this file, or null. Codes: role_level, not_on_team, team_role. */
    public function refusal(Company $company, string $signRole, User $user): ?string
    {
        if ($user->isAdmin()) {
            return null;
        }
        // 2026-12-27: a position's review in the office's chain (c:<position>) ranks as a review.
        $rank = self::SIGN_RANK[str_starts_with($signRole, 'c:') ? 'reviewed' : $signRole] ?? 99;
        $level = $user->role?->sign_level;
        if ($level !== null && $rank > (self::SIGN_RANK[$level] ?? 0)) {
            return 'role_level';
        }
        if ($signRole === 'eqr') {
            return null;
        }
        $members = $this->members($company);
        if ($members->isEmpty()) {
            return null;
        }
        $mine = $members->firstWhere('user_id', $user->id);
        if ($mine === null) {
            return 'not_on_team';
        }
        if ($rank > self::SIGN_RANK[self::TEAM_SIGNS[$mine->team_role] ?? 'prepared']) {
            return 'team_role';
        }

        // The office's chain: each reviewing position signs its own place, the highest one «reviewed».
        return SignChain::refusal($company, $signRole, $user);
    }

    /** The file's team, preparers first. */
    public function members(Company $company)
    {
        return EngagementMember::withoutGlobalScopes()->where('company_id', $company->id)->with('user.role')->get()
            ->sortBy(fn ($m) => [array_search($m->team_role, EngagementMember::ROLES, true), $m->user?->name])->values();
    }

    /** The ids of the files this user is on. */
    public static function filesOf(User $user): array
    {
        return EngagementMember::withoutGlobalScopes()->where('user_id', $user->id)->pluck('company_id')->all();
    }

    /**
     * Replaces the file's team; every member must be the office's active staff. Logged as one change (before → after).
     *
     * @param  list<array{user_id: int, team_role: string}>  $members
     */
    public function replace(Company $company, array $members, User $by): array
    {
        $before = $this->present($company);
        DB::transaction(function () use ($company, $members, $by) {
            EngagementMember::withoutGlobalScopes()->where('company_id', $company->id)->delete();
            foreach ($members as $m) {
                EngagementMember::withoutGlobalScopes()->create(['office_id' => $company->office_id, 'company_id' => $company->id,
                    'user_id' => $m['user_id'], 'team_role' => $m['team_role'], 'position' => $m['position'] ?? null, 'added_by' => $by->id]);
            }
        });
        $after = $this->present($company);
        if ($before !== $after) {
            AccessChange::record('team', $company->id, $company->name_ar, 'team_changed',
                array_map(fn ($m) => ['user' => $m['name'], 'team_role' => $m['team_role']], $before),
                array_map(fn ($m) => ['user' => $m['name'], 'team_role' => $m['team_role']], $after), $company->id, $company->office_id);
        }

        return $after;
    }

    /** @return list<array{user_id: int, name: string, username: ?string, team_role: string, signs_up_to: string, role: ?string, sign_level: ?string}> */
    public function present(Company $company): array
    {
        $positions = SignChain::positions($company->office_id);

        return $this->members($company)->map(fn (EngagementMember $m) => [
            'position' => ($p = SignChain::positionOf($m, $positions))['key'] ?? null,
            'position_title' => $p['title'] ?? null,
            'user_id' => $m->user_id,
            'name' => (string) $m->user?->name,
            'username' => $m->user?->username,
            'team_role' => $m->team_role,
            'team_role_name' => __("access.team_roles.{$m->team_role}"),
            'signs_up_to' => self::TEAM_SIGNS[$m->team_role],
            'role' => $m->user?->role?->name(),
            'sign_level' => $m->user?->role?->sign_level,
        ])->all();
    }
}
