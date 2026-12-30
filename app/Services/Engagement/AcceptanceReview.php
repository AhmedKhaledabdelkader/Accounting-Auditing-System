<?php

namespace App\Services\Engagement;

use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\User;
use App\Services\Access\Team;
use App\Services\Documents\EngagementFacts;

/**
 * The acceptance or continuance of a client's year and the team's independence (ISA 210/220, ISQM 1/2; 2026-12-08).
 *
 * The checklist (config/acceptance.php) comes answered where the client's file already says it: the registration (valid,
 * its activity), the trial balance's going-concern indicators, the team assigned (competence and time). The risk is worked
 * out from the answers, the decision is the partner's (a high risk accepted needs its safeguards, and suggests the quality
 * review). Each member of the file's team declares their own independence (no one declares for another); a member not
 * independent stops the release. A first engagement asks for the predecessor auditor's communication (ISA 510/ISQM).
 *
 * Saved on the plan's `acceptance_review`: {answers: {Q1: {answer, note}}, decision, safeguards, predecessor: {name, date, response},
 * eqr: {required, reason, user_id, user_name}, declarations: {user_id: {name, independent, threats, safeguards, at}}}.
 */
final class AcceptanceReview
{
    public function __construct(private readonly Team $team) {}

    /** The paper as the page shows it: the questions with the suggested answers, the risk, the declarations against the team. */
    public function state(Company $company, int $year): array
    {
        $plan = AuditPlan::of($company, $year);
        $saved = (array) ($plan->acceptance_review ?? []);
        $suggested = $this->suggestions($company, $year);
        $questions = [];
        foreach ((array) config('acceptance.questions') as $code => $q) {
            $a = (array) ($saved['answers'][$code] ?? []);
            $questions[] = ['code' => $code, 'group' => $q['group'], 'text' => $q['text'], 'risk_if' => $q['risk_if'],
                'answer' => $a['answer'] ?? null, 'note' => (string) ($a['note'] ?? ''),
                'suggested' => $suggested[$code]['answer'] ?? null, 'suggested_note' => $suggested[$code]['note'] ?? null, 'source' => $suggested[$code]['source'] ?? null];
        }
        $members = $this->team->present($company);
        $eqr = (array) ($saved['eqr'] ?? []);
        $annual = self::annualOf(array_merge(array_column($members, 'user_id'), ! empty($eqr['user_id']) ? [(int) $eqr['user_id']] : []), $year);
        $firstYear = $this->firstYear($company, $year);
        $risk = self::risk((array) ($saved['answers'] ?? []));
        $eqrReasons = $this->eqrReasons($company, $year, $risk, (array) ($saved['answers'] ?? []));

        return [
            'year' => $year,
            'questions' => $questions,
            'risk' => $risk,
            'decision' => $saved['decision'] ?? null,
            'safeguards' => (string) ($saved['safeguards'] ?? ''),
            'first_year' => $firstYear,
            'predecessor' => (object) ($saved['predecessor'] ?? []),
            'eqr' => ['required' => $eqr['required'] ?? null, 'reason' => (string) ($eqr['reason'] ?? ''), 'user_id' => $eqr['user_id'] ?? null,
                'user_name' => $eqr['user_name'] ?? null, 'suggested' => $eqrReasons !== [], 'suggested_reasons' => $eqrReasons],
            'declarations' => self::declarationsAgainst($members, $eqr, (array) ($saved['declarations'] ?? []), $annual),
            'members' => $members,
            'status' => self::done($saved, $members, $firstYear, $annual),
        ];
    }

    /**
     * The answers the client's file already gives, each with where it was read: the registration, the trial balance's going
     * concern, the team, last year's statements read.
     */
    public function suggestions(Company $company, int $year): array
    {
        $out = [];
        $reg = (array) ($company->profile['registration'] ?? []);
        if (! empty($reg['file']) && trim((string) ($company->cr_number ?: ($reg['number'] ?? ''))) !== '') {
            $activity = trim((string) ($company->activity ?: ($reg['activity'] ?? '')));
            $out['Q2'] = ['answer' => 'yes', 'source' => 'registration',
                'note' => 'السجل التجاري رقم '.($company->cr_number ?: $reg['number']).($activity !== '' ? '، النشاط: '.$activity : '').'.'];
        }
        $gc = (new EngagementFacts($company, $year))->goingConcern();
        $ind = [];
        if ($gc['accumulated_losses'] > 0) {
            $ind[] = 'خسائر متراكمة '.number_format($gc['accumulated_losses'], 0).($gc['losses_half_capital'] ? ' (نصف رأس المال أو أكثر)' : '');
        }
        if ($gc['working_capital_deficit'] > 0) {
            $ind[] = 'عجز رأس مال عامل '.number_format($gc['working_capital_deficit'], 0);
        }
        if ($gc['net_loss'] > 0) {
            $ind[] = 'صافي خسارة '.number_format($gc['net_loss'], 0);
        }
        if (\App\Services\Audit\Materiality::report($company, $year) !== null) {
            $out['Q3'] = $ind === [] ? ['answer' => 'no', 'source' => 'trial_balance', 'note' => 'لا خسائر متراكمة ولا عجز في رأس المال العامل حسب ميزان المراجعة.']
                : ['answer' => 'yes', 'source' => 'trial_balance', 'note' => implode('، ', $ind).'.'];
        }
        $roles = array_column($this->team->present($company), 'team_role');
        $full = count(array_intersect(['preparer', 'reviewer', 'partner'], $roles)) === 3;
        $out['Q6'] = ['answer' => $full ? 'yes' : 'no', 'source' => 'team',
            'note' => $full ? 'فريق الملف معيَّن: معد ومدير مراجعة وشريك.' : 'فريق الملف غير مكتمل بعد (يلزم معد ومدير مراجعة وشريك).'];
        if ($this->firstYear($company, $year) === false) {
            $out['Q10'] = ['answer' => null, 'source' => 'prior', 'note' => 'ارتباط مستمر: راجع عدد السنوات التي وقّع فيها الشريك على هذا العميل.'];
        }

        return $out;
    }

    /** No earlier year of this client in the office (no plan, no statements of the year before read as this office's). */
    public function firstYear(Company $company, int $year): bool
    {
        $earlier = AuditPlan::withoutGlobalScopes()->where('company_id', $company->id)->where('year', '<', $year)->whereNotNull('release')->exists();
        $report = \App\Services\Audit\Materiality::report($company, $year);
        $priorReport = $report?->prior_report_id !== null;

        return ! $earlier && ! $priorReport;
    }

    /** The risk the answers give: an integrity doubt is high; three answers raising it high, one medium; null before any answer. */
    public static function risk(array $answers): ?string
    {
        $qs = (array) config('acceptance.questions');
        $raised = 0;
        $any = false;
        foreach ($qs as $code => $q) {
            $a = $answers[$code]['answer'] ?? null;
            if ($a === null) {
                continue;
            }
            $any = true;
            if ($a === $q['risk_if']) {
                if (! empty($q['integrity'])) {
                    return 'high';
                }
                $raised++;
            }
        }

        return ! $any ? null : ($raised >= 3 ? 'high' : ($raised >= 1 ? 'medium' : 'low'));
    }

    /** Why the quality review is suggested (ISQM 2): the risk high, a going-concern doubt, last year's opinion modified, the public interest. */
    private function eqrReasons(Company $company, int $year, ?string $risk, array $answers): array
    {
        $out = [];
        if ($risk === 'high') {
            $out[] = 'high_risk';
        }
        if (($answers['Q3']['answer'] ?? null) === 'yes') {
            $out[] = 'going_concern';
        }
        if (($answers['Q4']['answer'] ?? null) === 'yes') {
            $out[] = 'prior_modified';
        }
        if (in_array($company->legal_form, ['joint_stock', 'closed_joint_stock'], true)) {
            $out[] = 'public_interest';
        }

        return $out;
    }

    /** Each member of the team (and the quality reviewer) with their declaration, or none yet. */
    /**
     * خطة 9/10 (البند 5): each member's yearly independence declaration (the office's register, «التطوير المهني
     * والإقرارات») for the file's year or the one after, by user id: {independent, at}. The file's own declaration is
     * checked against it: a member not independent this year, or whose yearly declaration changed after they declared on
     * the file (their circumstances changed), declares on the file again.
     *
     * @param  list<int>  $userIds
     * @return array<int, array{independent: bool, at: ?string}>
     */
    public static function annualOf(array $userIds, int $year): array
    {
        if ($userIds === [] || ! \Illuminate\Support\Facades\Schema::hasTable('annual_declarations')) {
            return [];
        }
        $out = [];
        foreach (\Illuminate\Support\Facades\DB::table('annual_declarations')->whereIn('user_id', $userIds)->whereIn('year', [$year, $year + 1])
            ->orderBy('year')->get() as $r) {
            $out[(int) $r->user_id] = ['independent' => (bool) $r->independent, 'at' => $r->declared_at];
        }

        return $out;
    }

    public static function declarationsAgainst(array $members, array $eqr, array $declarations, array $annual = []): array
    {
        $people = array_map(fn ($m) => ['user_id' => (int) $m['user_id'], 'name' => $m['name'], 'team_role' => $m['team_role']], $members);
        if (! empty($eqr['required']) && ! empty($eqr['user_id'])) {
            $people[] = ['user_id' => (int) $eqr['user_id'], 'name' => (string) ($eqr['user_name'] ?? ''), 'team_role' => 'eqr'];
        }
        $out = [];
        foreach ($people as $p) {
            $d = $declarations[(string) $p['user_id']] ?? null;
            $y = $annual[$p['user_id']] ?? null;
            $out[] = $p + ['declared' => $d !== null, 'independent' => $d['independent'] ?? null, 'threats' => (string) ($d['threats'] ?? ''),
                'safeguards' => (string) ($d['safeguards'] ?? ''), 'at' => $d['at'] ?? null,
                'annual' => $y,
                // The yearly declaration changed after the file's: circumstances changed, the member declares on the file again.
                'redeclare' => $d !== null && $y !== null && $y['at'] !== null && ($d['at'] ?? null) !== null && (string) $y['at'] > (string) $d['at']];
        }

        return $out;
    }

    /**
     * What the paper still needs (cheap: the engagement's status reads it on every request): every question answered, a
     * decision (a high risk accepted only with safeguards; declined stops the file), the predecessor in a first year, the
     * quality review decided (and its reviewer named when required), every member's declaration, none not independent
     * without safeguards.
     *
     * @return array{started: bool, complete: bool, missing: list<string>, declined: bool, not_independent: list<string>, eqr_user: ?int}
     */
    public static function done(array $saved, array $members, ?bool $firstYear = null, array $annual = []): array
    {
        $missing = [];
        $answers = (array) ($saved['answers'] ?? []);
        foreach (array_keys((array) config('acceptance.questions')) as $code) {
            if (($answers[$code]['answer'] ?? null) === null) {
                $missing[] = 'questions';
                break;
            }
        }
        $decision = $saved['decision'] ?? null;
        if ($decision === null) {
            $missing[] = 'decision';
        }
        $risk = self::risk($answers);
        if (in_array($decision, ['accept', 'accept_with_safeguards'], true) && ($risk === 'high' || $decision === 'accept_with_safeguards') && trim((string) ($saved['safeguards'] ?? '')) === '') {
            $missing[] = 'safeguards';
        }
        $firstYear ??= (bool) ($saved['first_year'] ?? false);
        if ($firstYear && (trim((string) ($saved['predecessor']['name'] ?? '')) === '' || empty($saved['predecessor']['date']))) {
            $missing[] = 'predecessor';
        }
        $eqr = (array) ($saved['eqr'] ?? []);
        if (! array_key_exists('required', $eqr) || $eqr['required'] === null) {
            $missing[] = 'eqr';
        } elseif ($eqr['required'] && empty($eqr['user_id'])) {
            $missing[] = 'eqr_user';
        }
        $declarations = (array) ($saved['declarations'] ?? []);
        $people = self::declarationsAgainst($members, $eqr, $declarations, $annual);
        $notIndependent = [];
        foreach ($people as $p) {
            if (! $p['declared'] || $p['redeclare']) {
                $missing[] = 'declarations';
            } elseif (($p['independent'] === false || ($p['annual']['independent'] ?? true) === false) && trim($p['safeguards']) === '') {
                // Not independent on the file, or by their yearly declaration, with no safeguards written on the file.
                $notIndependent[] = $p['name'];
            }
        }
        if ($people === []) {
            $missing[] = 'team';
        }

        return ['started' => $saved !== [], 'complete' => array_unique($missing) === [] && $notIndependent === [] && $decision !== 'decline',
            'missing' => array_values(array_unique($missing)), 'declined' => $decision === 'decline', 'not_independent' => $notIndependent,
            'eqr_user' => ! empty($eqr['required']) ? ($eqr['user_id'] ?? null) : null];
    }

    public static function rules(): array
    {
        $codes = array_keys((array) config('acceptance.questions'));

        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'answers' => ['nullable', 'array:'.implode(',', $codes)],
            'answers.*' => ['array'],
            'answers.*.answer' => ['nullable', 'in:'.implode(',', (array) config('acceptance.answers'))],
            'answers.*.note' => ['nullable', 'string', 'max:2000'],
            'decision' => ['nullable', 'in:'.implode(',', (array) config('acceptance.decisions'))],
            'safeguards' => ['nullable', 'string', 'max:5000'],
            'predecessor' => ['nullable', 'array'],
            'predecessor.name' => ['nullable', 'string', 'max:255'],
            'predecessor.date' => ['nullable', 'date_format:Y-m-d'],
            'predecessor.response' => ['nullable', 'string', 'max:5000'],
            'eqr' => ['nullable', 'array'],
            'eqr.required' => ['nullable', 'boolean'],
            'eqr.reason' => ['nullable', 'string', 'max:2000'],
            'eqr.user_id' => ['nullable', 'integer'],
        ];
    }

    public static function declarationRules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'independent' => ['required', 'boolean'],
            'threats' => ['nullable', 'string', 'max:3000', 'required_if:independent,false'],
            'safeguards' => ['nullable', 'string', 'max:3000'],
        ];
    }

    /** The saved paper from a valid request (the declarations are kept: each is its own person's). */
    public static function clean(array $d, array $before, ?User $eqrUser, bool $firstYear): array
    {
        $answers = [];
        foreach ((array) ($d['answers'] ?? []) as $code => $a) {
            if (($a['answer'] ?? null) !== null || trim((string) ($a['note'] ?? '')) !== '') {
                $answers[$code] = array_filter(['answer' => $a['answer'] ?? null, 'note' => trim((string) ($a['note'] ?? ''))], fn ($v) => $v !== null && $v !== '');
            }
        }
        $pred = array_filter(['name' => trim((string) ($d['predecessor']['name'] ?? '')), 'date' => $d['predecessor']['date'] ?? null,
            'response' => trim((string) ($d['predecessor']['response'] ?? ''))], fn ($v) => $v !== null && $v !== '');
        $eqr = null;
        if (isset($d['eqr']) && array_key_exists('required', (array) $d['eqr']) && $d['eqr']['required'] !== null) {
            $eqr = ['required' => (bool) $d['eqr']['required'], 'reason' => trim((string) ($d['eqr']['reason'] ?? ''))];
            if ($eqr['required'] && $eqrUser !== null) {
                $eqr += ['user_id' => $eqrUser->id, 'user_name' => $eqrUser->name];
            }
        }
        $out = array_filter(['answers' => $answers, 'decision' => $d['decision'] ?? null, 'safeguards' => trim((string) ($d['safeguards'] ?? '')),
            'predecessor' => $pred, 'eqr' => $eqr, 'declarations' => $before['declarations'] ?? [],
            // Kept as it was when saved (the status reads it without the client's history).
            'first_year' => $firstYear ?: null], fn ($v) => $v !== null && $v !== '' && $v !== []);
        // A quality reviewer replaced: their predecessor's declaration goes (a team member's stays).
        if (! empty($before['eqr']['user_id']) && ($eqr['user_id'] ?? null) !== $before['eqr']['user_id'] && isset($out['declarations'])) {
            unset($out['declarations'][(string) $before['eqr']['user_id']]);
        }

        return $out;
    }
}
