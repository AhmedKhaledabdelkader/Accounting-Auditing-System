<?php

namespace App\Services\Engagement;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\EngagementException;
use App\Models\User;
use App\Services\Access\Team;

/**
 * 2026-12-13 (خطة 9/10، البند 1): the yellow lock and the exceptions register.
 *
 * Red: never passed (acceptance, independence, the partner's approval before release: the sign-off rules elsewhere).
 * Yellow: passed with a reason and a higher role's approval: a procedure not applicable, an alternative procedure, a
 * whole area not applicable. Each is kept in the register as it's answered in the program; changing its reason asks for
 * approval again; answering the procedure otherwise withdraws it. The area can't be reviewed while one waits or was
 * refused. Green (order of work, documents awaited) is never locked.
 *
 * Who approves: someone else than who asked, able to review this file (a reviewer or the partner of its team, or a role
 * signing at least «reviewed» where the file has no team). An office of one person approves its own, said in the log.
 */
final class Exceptions
{
    public const YELLOW_STATUSES = ['na' => 'procedure_na', 'alternative' => 'alternative'];

    /**
     * Brings the register in line with an area's answers just saved.
     *
     * @param  array  $s  the area as saved (items, na, na_reason)
     */
    public static function sync(Company $company, int $year, string $area, array $s, User $user): void
    {
        $wanted = [];
        foreach ($s['items'] ?? [] as $code => $item) {
            $kind = self::YELLOW_STATUSES[$item['status'] ?? ''] ?? null;
            if ($kind !== null) {
                $wanted[$kind.'|'.$code] = ['kind' => $kind, 'code' => (string) $code, 'reason' => trim((string) ($item['note'] ?? ''))];
            }
        }
        if (! empty($s['na'])) {
            $wanted['area_na|'] = ['kind' => 'area_na', 'code' => null, 'reason' => trim((string) ($s['na_reason'] ?? ''))];
        }
        $open = EngagementException::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('area', $area)
            ->whereIn('status', EngagementException::OPEN)->get();
        foreach ($open as $e) {
            $k = $e->kind.'|'.($e->code ?? '');
            if (! isset($wanted[$k])) {
                $e->update(['status' => 'withdrawn']);
                AuditLog::record($company, $year, 'exception_withdrawn', 'exception', $e->id, ['area' => $area, 'code' => $e->code, 'kind' => $e->kind]);

                continue;
            }
            if ($e->reason !== $wanted[$k]['reason']) {
                // A new reason is a new request: approved again by someone else.
                $before = ['reason' => $e->reason, 'status' => $e->status];
                $e->update(['reason' => $wanted[$k]['reason'], 'status' => 'pending', 'requested_by' => $user->id, 'requested_name' => $user->name,
                    'decided_by' => null, 'decided_name' => null, 'decided_at' => null, 'decision_note' => null]);
                AuditLog::record($company, $year, 'exception_changed', 'exception', $e->id, $before, ['reason' => $e->reason, 'status' => 'pending']);
            }
            unset($wanted[$k]);
        }
        foreach ($wanted as $w) {
            $e = EngagementException::withoutGlobalScopes()->create(['office_id' => $company->office_id, 'company_id' => $company->id, 'year' => $year,
                'kind' => $w['kind'], 'area' => $area, 'code' => $w['code'], 'reason' => $w['reason'],
                'requested_by' => $user->id, 'requested_name' => $user->name, 'status' => 'pending']);
            AuditLog::record($company, $year, 'exception_requested', 'exception', $e->id, null, ['area' => $area, 'code' => $w['code'], 'kind' => $w['kind'], 'reason' => $w['reason']]);
        }
    }

    /** The file's register, newest first: every request, decided or not (withdrawn ones too, as history). */
    public static function of(Company $company, int $year): array
    {
        return EngagementException::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)
            ->orderByDesc('id')->get()->map(fn (EngagementException $e) => self::present($e))->all();
    }

    /** @return array<string, array> the area's open entries by procedure code ('' for the whole area) */
    public static function ofArea(Company $company, int $year, string $area): array
    {
        $out = [];
        foreach (EngagementException::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('area', $area)
            ->whereIn('status', EngagementException::OPEN)->get() as $e) {
            $out[$e->code ?? ''] = self::present($e);
        }

        return $out;
    }

    /** How many of the area's entries still stop its review: waiting, or refused. */
    public static function stopping(string $companyId, int $year, string $area): array
    {
        $q = EngagementException::withoutGlobalScopes()->where('company_id', $companyId)->where('year', $year)->where('area', $area);

        return ['pending' => (clone $q)->where('status', 'pending')->count(), 'rejected' => (clone $q)->where('status', 'rejected')->count()];
    }

    /**
     * Approves or refuses an entry.
     *
     * @return ?string why not: already_decided, same_person, not_allowed
     */
    public static function decide(Company $company, EngagementException $e, string $decision, ?string $note, User $user): ?string
    {
        if ($e->status !== 'pending') {
            return 'already_decided';
        }
        $single = Engagement::singlePerson($company);
        if ((int) $e->requested_by === (int) $user->id && ! $single) {
            return 'same_person';
        }
        if (app(Team::class)->refusal($company, 'reviewed', $user) !== null) {
            return 'not_allowed';
        }
        $e->update(['status' => $decision === 'approved' ? 'approved' : 'rejected', 'decided_by' => $user->id, 'decided_name' => $user->name,
            'decided_at' => now(), 'decision_note' => $note !== null && trim($note) !== '' ? trim($note) : null]);
        AuditLog::record($company, $e->year, 'exception_'.$e->status, 'exception', $e->id, ['status' => 'pending'],
            ['status' => $e->status, 'note' => $e->decision_note] + ((int) $e->requested_by === (int) $user->id ? ['same_person' => true] : []));
        app(Engagement::class)->forget($company, $e->year);

        return null;
    }

    public static function present(EngagementException $e): array
    {
        return ['id' => $e->id, 'kind' => $e->kind, 'area' => $e->area, 'code' => $e->code, 'reason' => $e->reason,
            'requested_by' => $e->requested_by, 'requested_name' => $e->requested_name, 'requested_at' => $e->created_at?->toDateTimeString(),
            'status' => $e->status, 'decided_name' => $e->decided_name, 'decided_at' => $e->decided_at?->toDateTimeString(), 'decision_note' => $e->decision_note];
    }
}
