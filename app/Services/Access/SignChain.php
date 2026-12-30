<?php

namespace App\Services\Access;

use App\Models\Company;
use App\Models\EngagementMember;
use App\Models\Office;
use App\Models\User;

/**
 * 2026-12-27 (مريم): the office's own positions and sign-off chain. The office owner names the positions of their audit team
 * in order (مساعد مراجع، مراجع، مشرف، مدير مراجعة، شريك، …) and says what each does on a step: prepares (يُعِدّ), reviews
 * (يراجع) or approves (يعتمد). A file's team is made of those positions, any number of members.
 *
 * The sign-offs keep their three meanings (prepared → reviewed → approved: Engagement and the rest read them as before);
 * what the chain adds: when the file's team holds more than one reviewing position, each of them signs, in the office's
 * order, before the highest one gives the «reviewed» sign-off. The lower ones are kept as sign-offs `c:<position>`.
 * A file without a team is signed as before (by role), with the office's position titles.
 */
class SignChain
{
    public const KINDS = ['prepare', 'review', 'approve'];

    /** A team role for each kind (Team and the old screens read the team role). */
    public const TEAM_ROLE = ['prepare' => 'preparer', 'review' => 'reviewer', 'approve' => 'partner'];

    public static function defaults(): array
    {
        return [
            ['key' => 'p1', 'title' => 'المراجع', 'kind' => 'prepare'],
            ['key' => 'p2', 'title' => 'مدير المراجعة', 'kind' => 'review'],
            ['key' => 'p3', 'title' => 'الشريك', 'kind' => 'approve'],
        ];
    }

    /** The office's positions in order (its own, else the three defaults). */
    public static function positions(?int $officeId): array
    {
        $saved = $officeId ? (array) ((Office::find($officeId)?->profile ?? [])['positions'] ?? []) : [];
        $out = array_values(array_filter($saved, fn ($p) => is_array($p) && isset($p['key'], $p['title'], $p['kind']) && in_array($p['kind'], self::KINDS, true)));

        return $out !== [] ? $out : self::defaults();
    }

    /** Saves the office's positions: titles kept as typed, keys kept for positions that stay (a team keeps its places). */
    public static function save(Office $office, array $positions): array
    {
        $used = [];
        $clean = [];
        foreach ($positions as $p) {
            $title = trim((string) ($p['title'] ?? ''));
            $kind = (string) ($p['kind'] ?? '');
            if ($title === '' || ! in_array($kind, self::KINDS, true)) {
                continue;
            }
            $key = preg_match('/^p\d{1,4}$/', (string) ($p['key'] ?? '')) && ! isset($used[$p['key']]) ? $p['key'] : null;
            if ($key === null) {
                $n = 1;
                while (isset($used["p{$n}"]) || collect($positions)->contains(fn ($x) => ($x['key'] ?? null) === "p{$n}")) {
                    $n++;
                }
                $key = "p{$n}";
            }
            $used[$key] = true;
            $clean[] = ['key' => $key, 'title' => mb_substr($title, 0, 60), 'kind' => $kind];
        }
        $profile = (array) ($office->profile ?? []);
        $profile['positions'] = $clean;
        $office->profile = $profile;
        $office->save();

        return self::positions($office->id);
    }

    /** A member's position: the one chosen, else the office's first of their team role's kind. */
    public static function positionOf(EngagementMember $m, array $positions): ?array
    {
        if ($m->position && ($p = collect($positions)->firstWhere('key', $m->position))) {
            return $p;
        }
        $kind = array_search($m->team_role, self::TEAM_ROLE, true);

        return collect($positions)->firstWhere('kind', $kind) ?: null;
    }

    /**
     * The file's chain, in order: [{role, title, kind, position}]. prepared; each reviewing position on the team below the
     * highest (role c:<key>); reviewed (the highest reviewing position on the team); approved.
     */
    public static function chain(Company $company): array
    {
        $positions = self::positions($company->office_id);
        $members = EngagementMember::withoutGlobalScopes()->where('company_id', $company->id)->get();
        $title = fn (string $kind, bool $last = false) => ($last ? collect($positions)->where('kind', $kind)->last() : collect($positions)->firstWhere('kind', $kind))['title'] ?? null;
        $chain = [];
        if ($members->isEmpty()) {
            $chain[] = ['role' => 'prepared', 'title' => $title('prepare') ?? 'المراجع', 'kind' => 'prepare', 'position' => null];
            $chain[] = ['role' => 'reviewed', 'title' => $title('review', true) ?? 'مدير المراجعة', 'kind' => 'review', 'position' => null];
            $chain[] = ['role' => 'approved', 'title' => $title('approve') ?? 'الشريك', 'kind' => 'approve', 'position' => null];

            return $chain;
        }
        $onTeam = [];
        foreach ($members as $m) {
            if ($p = self::positionOf($m, $positions)) {
                $onTeam[$p['key']] = true;
            }
        }
        $present = array_values(array_filter($positions, fn ($p) => isset($onTeam[$p['key']])));
        $preparers = array_values(array_filter($present, fn ($p) => $p['kind'] === 'prepare'));
        $reviewers = array_values(array_filter($present, fn ($p) => $p['kind'] === 'review'));
        $approvers = array_values(array_filter($present, fn ($p) => $p['kind'] === 'approve'));
        $chain[] = ['role' => 'prepared', 'title' => $preparers ? implode(' / ', array_column($preparers, 'title')) : ($title('prepare') ?? 'المراجع'), 'kind' => 'prepare', 'position' => null];
        foreach (array_slice($reviewers, 0, max(0, count($reviewers) - 1)) as $r) {
            $chain[] = ['role' => 'c:'.$r['key'], 'title' => $r['title'], 'kind' => 'review', 'position' => $r['key']];
        }
        $top = end($reviewers) ?: null;
        $chain[] = ['role' => 'reviewed', 'title' => $top['title'] ?? ($title('review', true) ?? 'مدير المراجعة'), 'kind' => 'review', 'position' => $top['key'] ?? null];
        $chain[] = ['role' => 'approved', 'title' => $approvers ? implode(' / ', array_column($approvers, 'title')) : ($title('approve') ?? 'الشريك'), 'kind' => 'approve', 'position' => null];

        return $chain;
    }

    /** The intermediate review sign-offs this file needs before «reviewed», in order. */
    public static function checks(Company $company): array
    {
        return array_values(array_filter(self::chain($company), fn ($c) => str_starts_with($c['role'], 'c:')));
    }

    /** The position title a user signs under on this file (their position on the team, else their role's name). */
    public static function titleFor(Company $company, User $user, string $role): ?string
    {
        $m = EngagementMember::withoutGlobalScopes()->where('company_id', $company->id)->where('user_id', $user->id)->first();
        if ($m && ($p = self::positionOf($m, self::positions($company->office_id)))) {
            return $p['title'];
        }
        $c = collect(self::chain($company))->firstWhere('role', $role);

        return $c['title'] ?? $user->role?->name();
    }

    /**
     * Why this team member may not give this sign-off because of the chain (codes of engagement.sign_errors), or null:
     * a check is given by its position; «reviewed» by the highest reviewing position when the team has several.
     */
    public static function refusal(Company $company, string $role, User $user): ?string
    {
        if ($user->isAdmin()) {
            return null;
        }
        $chain = self::chain($company);
        $need = collect($chain)->firstWhere('role', $role);
        if (! str_starts_with($role, 'c:') && ($role !== 'reviewed' || self::checks($company) === [])) {
            return null;
        }
        if ($need === null) {
            return 'unknown_role';
        }
        $m = EngagementMember::withoutGlobalScopes()->where('company_id', $company->id)->where('user_id', $user->id)->first();
        $mine = $m ? self::positionOf($m, self::positions($company->office_id)) : null;
        if ($mine === null) {
            return 'not_on_team';
        }
        // The approving positions may sign any review; a reviewing position signs only its own place in the chain.
        if ($mine['kind'] === 'approve' || $mine['key'] === $need['position']) {
            return null;
        }

        return 'team_role';
    }
}
