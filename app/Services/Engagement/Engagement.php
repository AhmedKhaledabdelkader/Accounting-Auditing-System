<?php

namespace App\Services\Engagement;

use App\Models\AdjustingEntry;
use App\Models\AuditFinding;
use App\Models\AuditPlan;
use App\Models\AuditRisk;
use App\Models\ClassificationRun;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\EngagementSignoff;
use App\Models\FinancialReport;
use App\Models\MaterialityVersion;
use App\Models\PreparedPaper;
use App\Models\ReviewNote;
use App\Models\User;
use App\Services\Audit\AuditProcedures;
use App\Services\Audit\Materiality;
use App\Services\Audit\RevenueSampling;
use App\Support\ClientSteps;

/**
 * The engagement file of a client's year (config/engagement.php): every step with its status, its sign-offs and whether it
 * is locked, the blockers (code, message, link), the current phase and the next step. Everything is decided here, once: the
 * pages and the API only show it.
 *
 * A step's status: not_started, in_progress, waiting_client (the client owes documents), ready_for_review (its work is done:
 * and, for a step that is signed, signed by its preparer), approved (signed by a reviewer — the materiality: a version approved).
 * A sign-off holds the step's content as it was (a hash): a content changed since makes it void, so the step is signed again.
 * A step whose `requires` aren't done is locked (its page refuses); its `after` are said, not enforced.
 */
final class Engagement
{
    public const STATUSES = ['not_started', 'in_progress', 'waiting_client', 'ready_for_review', 'approved'];

    /** The log's action of going on with a step not finished, with its reason. */
    public const CONTINUED = 'continued_unfinished';

    /** @var array<string, array> one build per client and year in a request */
    private array $memo = [];

    public static function steps(): array
    {
        return (array) config('engagement.steps');
    }

    public function forget(Company $company, int $year): void
    {
        unset($this->memo[spl_object_id(request())."|{$company->id}:{$year}"]);
    }

    /**
     * @return array{engagement_id: string, company_id: string, year: int, current_phase: ?string, next_step: ?string, steps: list<array>, blockers: list<array>, facts: array}
     */
    public function status(Company $company, int $year): array
    {
        // Kept for this request only (a controller, and so this service, may outlive one request).
        $key = spl_object_id(request())."|{$company->id}:{$year}";

        return $this->memo[$key] ??= $this->build($company, $year);
    }

    /**
     * Going on with a step not finished (a warning, never a lock): the reason is kept in the file's log and shown on the
     * warning. False: nothing waits on the step (it is done, or no step comes after it).
     */
    public function continuePast(Company $company, int $year, string $step, string $reason): bool
    {
        if (array_filter($this->status($company, $year)['blockers'], fn ($b) => $b['code'] === 'STEP_BEFORE_NOT_DONE' && $b['waits_on'] === $step) === []) {
            return false;
        }
        \App\Models\AuditLog::record($company, $year, self::CONTINUED, 'step', $step, null, ['reason' => $reason]);
        $this->forget($company, $year);

        return true;
    }

    private static function paperCount(string $kind): int
    {
        return count(array_filter(array_keys((array) config('paper_sources.sources')), fn ($k) => str_starts_with($k, $kind.'.')));
    }

    /** One step of the status. */
    public function step(Company $company, int $year, string $key): array
    {
        return collect($this->status($company, $year)['steps'])->firstWhere('step_key', $key);
    }

    /** Whether a step's page is locked (its requirements not done), when locks are enforced. */
    public function locked(Company $company, int $year, string $key): bool
    {
        return config('engagement.enforce_locks') && ($this->step($company, $year, $key)['locked'] ?? false);
    }

    /**
     * What a locked step waits on, step by step (2026-12-07: «ليه مش عارف يكمل قائمة الإكمال»): each required step not done,
     * its status, what it still needs — the preparer's signature only (its work done), the materiality approved, or its work
     * (said per step, with the audit program's areas counted) — and its own blockers, each with its link.
     *
     * @return list<array{step_key: string, status: string, complete: bool, locked: bool, needs: string, message_ar: string, message_en: string, blockers: list<array>, link: string}>
     */
    public function waitingOn(Company $company, int $year, string $key): array
    {
        $s = $this->status($company, $year);
        $steps = collect($s['steps'])->keyBy('step_key');
        $out = [];
        foreach ((array) (self::steps()[$key]['requires'] ?? []) as $dep) {
            $d = $steps[$dep];
            $done = $dep === 'materiality' ? $d['status'] === 'approved' : in_array($d['status'], ['ready_for_review', 'approved'], true);
            if ($done) {
                continue;
            }
            $signed = in_array($dep, (array) config('engagement.signed'), true);
            $needs = match (true) {
                $dep === 'materiality' => 'approve_materiality',
                $d['complete'] && $signed => 'preparer_sign',
                default => 'work',
            };
            $params = [];
            if ($needs === 'work' && $dep === 'procedures') {
                $areas = (array) (AuditPlan::of($company, $year)->procedures['areas'] ?? []);
                $catalogue = array_keys(AuditProcedures::catalogue());
                $params = ['done' => count(array_filter($catalogue, fn ($a) => ! empty($areas[$a]['na']) || ! empty($areas[$a]['prepared']))), 'total' => count($catalogue)];
            }
            $text = fn (string $lang) => $needs === 'work' && \Illuminate\Support\Facades\Lang::has("engagement.needs.{$dep}", $lang)
                ? __("engagement.needs.{$dep}", $params, $lang) : __("engagement.needs.{$needs}", [], $lang);
            $out[] = ['step_key' => $dep, 'status' => $d['status'], 'complete' => $d['complete'], 'locked' => $d['locked'], 'needs' => $needs,
                'message_ar' => $text('ar'), 'message_en' => $text('en'),
                'blockers' => array_values(array_map(fn ($b) => array_intersect_key($b, array_flip(['code', 'soft', 'message_ar', 'message_en', 'link'])),
                    array_filter($s['blockers'], fn ($b) => $b['step_key'] === $dep && $b['code'] !== 'STEP_BEFORE_NOT_DONE'))),
                'link' => $d['link']];
        }

        return $out;
    }

    /** The blockers of one step (the hard ones first). */
    public function blockersOf(Company $company, int $year, string $key): array
    {
        $b = array_values(array_filter($this->status($company, $year)['blockers'], fn ($x) => $x['step_key'] === $key));
        usort($b, fn ($x, $y) => $x['soft'] <=> $y['soft']);

        return $b;
    }

    private function build(Company $company, int $year): array
    {
        $f = $this->facts($company, $year);
        $steps = self::steps();
        // 29 ديسمبر 2026: خطوة قوائم اختيارية لكل مكتب (بيانات المكتب: qawaem_step، الافتراضي ظاهرة).
        if ((\App\Models\Office::find($company->office_id)?->profile['qawaem_step'] ?? true) === false) {
            unset($steps['qawaem']);
        }
        $signoffs = EngagementSignoff::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->get()->groupBy('step_key');
        $notes = ReviewNote::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('status', '!=', ReviewNote::CLOSED)
            ->get(['step_key'])->countBy('step_key')->all();
        $signed = (array) config('engagement.signed');

        $out = [];
        foreach ($steps as $key => $def) {
            [$started, $complete, $waiting] = $f['work'][$key];
            $hash = $f['hash'][$key];
            $sign = [];
            foreach ($signoffs->get($key, collect()) as $s) {
                $sign[$s->role] = ['user_id' => $s->user_id, 'name' => $s->user_name, 'title' => $s->title, 'at' => $s->signed_at?->toDateTimeString(), 'valid' => $s->content_hash === $hash];
            }
            $prepared = ($sign['prepared']['valid'] ?? false);
            $done = $complete && (! in_array($key, $signed, true) || $prepared);
            $status = match (true) {
                $key === 'materiality' && $f['version'] !== null => 'approved',
                $key !== 'materiality' && $done && (($sign['reviewed']['valid'] ?? false) || ($sign['approved']['valid'] ?? false)) => 'approved',
                $key !== 'materiality' && $done => 'ready_for_review',
                $waiting => 'waiting_client',
                $started => 'in_progress',   // nothing done yet (an empty register isn't progress)
                default => 'not_started',
            };
            $out[$key] = ['n' => $def['n'], 'phase' => $def['phase'], 'step_key' => $key, 'status' => $status, 'complete' => $complete,
                'prepared_by' => $sign['prepared']['name'] ?? null, 'reviewed_by' => $sign['reviewed']['name'] ?? null, 'approved_by' => $sign['approved']['name'] ?? null,
                'signoffs' => $sign, 'open_notes' => $notes[$key] ?? 0, 'locked' => false, 'hash' => $hash,
                // خطة 9/10 (البند 2): signed, then its data changed (a new trial balance, a changed entry, a risk…): the old
                // sign-off doesn't stand on new data, and the step says «تحتاج إعادة تقييم» until it's signed again.
                'reassess' => array_filter($sign, fn ($x) => ! $x['valid']) !== [],
                'link' => $this->link($company, $year, $key)];
        }

        $done = fn (string $k) => $k === 'materiality' ? $out[$k]['status'] === 'approved' : in_array($out[$k]['status'], ['ready_for_review', 'approved'], true);
        $blockers = [];
        $name = fn (string $k, string $lang) => __("engagement.steps.{$k}", [], $lang);
        // A `step` param is a step's key: named in each message's own language (BK-30: an English name in message_ar).
        $add = function (string $code, string $step, array $params = [], bool $soft = false, ?string $linkTo = null) use (&$blockers, $company, $year, $name) {
            $in = fn (string $lang) => self::named($params, $lang);
            $blockers[] = ['code' => $code, 'step_key' => $step, 'soft' => $soft,
                'message_ar' => __("engagement.blockers.{$code}", $in('ar'), 'ar'), 'message_en' => __("engagement.blockers.{$code}", $in('en'), 'en'),
                'link' => $this->link($company, $year, $linkTo ?? $step)] + (isset($params['step']) ? ['waits_on' => $params['step']] : []);
        };

        foreach ($steps as $key => $def) {
            foreach ($def['requires'] as $dep) {
                if (! $done($dep)) {
                    $out[$key]['locked'] = true;
                    $dep === 'materiality' ? $add('MATERIALITY_NOT_APPROVED', $key, [], false, 'materiality')
                        : $add('STEP_NOT_DONE', $key, ['step' => $dep], false, $dep);
                }
            }
            // 29 ديسمبر 2026: الإيداع في قوائم بعد إقفال الملف واكتماله: الخطوة مقفولة لحد ما الملف يتقفل.
            if ($key === 'qawaem' && ! FileClosure::closed($company->id, $year)) {
                $out[$key]['locked'] = true;
                $add('FILE_NOT_CLOSED_YET', $key, [], false, 'archive');
            }
            foreach ($def['after'] as $dep) {
                if (! $done($dep)) {
                    $add('STEP_BEFORE_NOT_DONE', $key, ['step' => $dep], true, $dep);
                }
            }
            if ($out[$key]['open_notes'] > 0) {
                $add('OPEN_REVIEW_NOTES', $key, ['count' => $out[$key]['open_notes']], true);
            }
        }

        // The step's own blockers.
        foreach ($f['blockers'] as $b) {
            $add($b[0], $b[1], $b[2], $b[3], $b[4] ?? null);   // a fifth: the step it links to (what to finish first)
        }
        // The release: nothing open anywhere, the misstatements within the materiality for an unmodified opinion.
        $allNotes = array_sum($notes);
        if ($allNotes > 0) {
            $add('NOTES_BLOCK_RELEASE', 'release', ['count' => $allNotes]);
        }

        // The release's gates (2026-12-08): the team's independence, the journal entries, the partner's review.
        if (config('engagement.release_gates')) {
            foreach ((array) config('engagement.gate_steps') as $g) {
                if (! $done($g)) {
                    $add('RELEASE_NEEDS_STEP', 'release', ['step' => $g], false, $g);
                }
            }
        }

        // A warning the accountant went on past, with their written reason (continuePast), says who, when and why.
        if (array_filter($blockers, fn ($b) => $b['code'] === 'STEP_BEFORE_NOT_DONE') !== []) {
            $past = \App\Models\AuditLog::where('company_id', $company->id)->where('year', $year)->where('action', self::CONTINUED)->orderBy('id')->get()->keyBy('target_id');
            foreach ($blockers as &$b) {
                if ($b['code'] === 'STEP_BEFORE_NOT_DONE' && ($log = $past->get($b['waits_on'])) !== null) {
                    $b['acknowledged'] = ['reason' => $log->after['reason'] ?? '', 'name' => $log->user_name, 'at' => $log->created_at?->toIso8601String()];
                }
            }
            unset($b);
        }

        // The current phase: the first with a step not done; the next step: the first not done and not locked.
        $current = $next = null;
        foreach ($out as $key => $s) {
            if (! $done($key)) {
                $current ??= $s['phase'];
                if (! $s['locked'] || ! config('engagement.enforce_locks')) {
                    $next ??= $key;
                }
            }
        }

        return ['engagement_id' => "{$company->id}:{$year}", 'company_id' => $company->id, 'year' => $year, 'current_phase' => $current, 'next_step' => $next,
            'steps' => array_values($out), 'blockers' => $blockers, 'facts' => $f['summary'],
            // خطة 9/10 (البند 6): the methodology version the file is worked under, and the one in force now.
            'methodology' => ['file' => AuditPlan::of($company, $year)->methodology, 'current' => (array) config('engagement.methodology')]];
    }

    /**
     * What the steps rest on: for each, [started, complete, waiting on the client], its content's hash, its own blockers.
     */
    private function facts(Company $company, int $year): array
    {
        $cs = ClientSteps::of($company);
        $report = Materiality::report($company, $year);
        $run = Materiality::run($company, $report);
        $plan = AuditPlan::of($company, $year);
        $version = MaterialityVersion::current($company, $year);
        $risks = AuditRisk::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->get();
        $requests = DocumentRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->whereNull('paper')->get(['id', 'status', 'optional']);
        $prepared = PreparedPaper::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('status', PreparedPaper::DONE)->whereNull('not_applicable')->get(['kind', 'updated_at']);
        $notApplicable = PreparedPaper::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->whereNotNull('not_applicable')->orderBy('key')->get(['kind', 'key', 'not_applicable']);
        $findings = AuditFinding::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->get(['status', 'updated_at']);
        $entries = AdjustingEntry::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->get(['id', 'status', 'updated_at']);
        $samples = RevenueSampling::samples($plan->sampling);
        $blockers = [];

        // 1. Acceptance: the client's details, registration and articles; what is missing named (FE-22).
        $acceptance = [$cs['details']['done'] || $cs['registration']['done'], $cs['details']['done'] && $cs['registration']['done'] && $cs['articles']['done'], false];
        if (! $acceptance[1] && ($missing = self::acceptanceMissing($company)) !== []) {
            $blockers[] = ['ACCEPTANCE_MISSING', 'acceptance', ['fields' => $missing], false];
        }
        // 2–4. The trial balance, last year's, the classification.
        $unclassified = $run === null ? null : count(array_filter((array) ($run->result['data'] ?? []), fn ($r) => ($r['row_type'] ?? 'account') === 'account' && ($r['sub_class'] ?? null) === null));
        $priorSource = $report?->prior_figures['source'] ?? 'none';
        $prior = [$cs['prior']['done'], in_array($priorSource, ['statements', 'report', 'run', 'manual'], true) || ($report === null && $cs['prior']['done']), false];
        if ($run !== null && $unclassified > 0) {
            $blockers[] = ['UNCLASSIFIED_ROWS', 'classification', ['count' => $unclassified], false];
        }

        // 5. The risks: none left as suggested; every significant one answered by a test of details.
        $suggested = $risks->where('status', AuditRisk::SUGGESTED)->count();
        $accepted = $risks->where('status', AuditRisk::ACCEPTED);
        if ($suggested > 0) {
            $blockers[] = ['SUGGESTED_RISKS', 'risks', ['count' => $suggested], false];
        }
        $unanswered = RiskRegister::unanswered($accepted, $plan);
        foreach ($unanswered as $r) {
            $blockers[] = ['SIGNIFICANT_RISK_UNANSWERED', 'procedures', ['risk' => mb_substr($r->description, 0, 80)], false];
        }

        // 6. The materiality: a version approved; a draft changed since is said.
        if ($version !== null && ! empty($plan->materiality) && ($version->choice ?? null) !== null && MaterialityVersions::choiceOf($plan->materiality) != MaterialityVersions::choiceOf($version->choice)) {
            $blockers[] = ['MATERIALITY_DRAFT_CHANGED', 'materiality', ['version' => $version->version], true];
        }

        // 7. The plan: every area signed or not applicable, no significant risk without its test.
        $procedures = [! empty($plan->procedures['areas']), AuditProcedures::complete($plan->procedures) && $unanswered === [], false];

        // How far the program is, once started (2026-12-30: the step only said «not finished»).
        if ($procedures[0] && ! AuditProcedures::complete($plan->procedures)) {
            $areas = (array) ($plan->procedures['areas'] ?? []);
            $catalogue = array_keys(AuditProcedures::catalogue());
            $blockers[] = ['PROCEDURES_INCOMPLETE', 'procedures', ['total' => count($catalogue),
                'done' => count(array_filter($catalogue, fn ($a) => ! empty($areas[$a]['na']) || ! empty($areas[$a]['prepared'])))], true];
        }

        // 8. The evidence.
        $awaited = $requests->filter(fn ($r) => ! $r->optional && in_array($r->status, AuditProcedures::AWAITED, true))->count();
        $closed = $requests->whereIn('status', [DocumentRequest::ACCEPTED, DocumentRequest::NOT_APPLICABLE])->count();
        if ($awaited > 0) {
            $blockers[] = ['REQUIREMENTS_AWAITED', 'requirements', ['count' => $awaited], true];
        }
        $papers = $prepared->where('kind', 'paper');
        $recalc = $prepared->where('kind', 'recalc');

        // 9. The samples: each fully tested, on the materiality in force.
        $untested = $reassess = $undecided = 0;
        foreach ($samples as $s) {
            $results = array_filter((array) ($s['results'] ?? []), fn ($r) => ($r['audited'] ?? null) !== null);
            $untested += count($results) < count($s['selected']) ? 1 : 0;
            $reassess += $version !== null && ($s['materiality_version_id'] ?? null) !== $version->id ? 1 : 0;
            // خطة 9/10 (البند 6): a sample that found a misstatement needs the decision recorded (extend, alternative, conclude).
            if (count($results) === count($s['selected']) && empty($s['deviation']['choice'])
                && (RevenueSampling::evaluate($s, (array) ($plan->sales ?? []), $version?->performance)['deviation_needed'] ?? false)) {
                $undecided++;
            }
        }
        if ($undecided > 0) {
            $blockers[] = ['SAMPLE_DEVIATION_UNDECIDED', 'sampling', ['count' => $undecided], false];
        }
        if ($untested > 0) {
            $blockers[] = ['SAMPLES_NOT_TESTED', 'sampling', ['count' => $untested], false];
        }
        if ($reassess > 0) {
            $blockers[] = ['SAMPLES_REASSESS', 'sampling', ['count' => $reassess], false];
        }

        // 10. The findings and the entries.
        $openFindings = $findings->where('status', AuditFinding::OPEN)->count();
        $undecided = $entries->whereIn('status', [AdjustingEntry::PROPOSED, AdjustingEntry::ACCEPTED])->count();
        if ($undecided > 0) {
            $blockers[] = ['ENTRIES_UNDECIDED', 'adjustments', ['count' => $undecided], false];
            $blockers[] = ['ENTRIES_UNDECIDED', 'zakat', ['count' => $undecided], true];
            $blockers[] = ['ENTRIES_UNDECIDED', 'statements', ['count' => $undecided], true];
        }

        // 11–12. Zakat and the statements. FE-04: the owners decide zakat or tax; a company without its articles can't finish it.
        $zakat = ! empty($report?->zakat_tax['applied']) || ! empty($report?->zakat_tax['inputs']);
        $ownersUnknown = $report !== null && $company->ownersSource() === null && empty($report->zakat_tax['inputs']['saudi_share']);
        if ($ownersUnknown) {
            $blockers[] = ['ZAKAT_ARTICLES_MISSING', 'zakat', [], false, 'acceptance'];
        }
        $stale = $report !== null && $run !== null && $report->run_result_hash !== null && $report->run_result_hash !== app(\App\Services\Statements\ReportSource::class)->hash($run);
        if ($stale) {
            $blockers[] = ['STATEMENTS_STALE', 'statements', [], false];
        }

        // 13. Completion: the three answers.
        $completion = (array) ($plan->completion ?? []);
        $answered = count(array_filter([$completion['subsequent_events'] ?? null, $completion['going_concern'] ?? null, $completion['representations'] ?? null]));

        // 14. The release: the opinion against the misstatements and the going concern.
        $release = (array) ($plan->release ?? []);
        $summary = Misstatements::totals($company, $year, $plan, $version);
        $opinion = $release['opinion'] ?? null;
        if ($summary['above_materiality'] && in_array($opinion, [null, 'unmodified'], true)) {
            $blockers[] = ['MISSTATEMENTS_ABOVE_MATERIALITY', 'release', ['total' => number_format($summary['uncorrected'], 2), 'overall' => number_format((float) $version?->overall, 2)], false];
        }
        $gc = $completion['going_concern'] ?? null;
        if (($gc === 'uncertainty_not_disclosed' && in_array($opinion, [null, 'unmodified'], true)) || ($gc === 'not_appropriate' && $opinion !== null && $opinion !== 'adverse')) {
            $blockers[] = ['GOING_CONCERN_CONFLICT', 'release', [], false];
        }
        if ($report === null) {
            $blockers[] = ['NO_STATEMENTS', 'release', [], false];
        }

        // 5a. The planning papers (2026-12-07): each complete as PlanningPapers says (what the data gives isn't counted until saved).
        // Read from what was saved only (cheap: the status is built on every request, the home page for every file).
        $understanding = PlanningPapers::understandingDone((array) ($plan->understanding ?? []));
        $controls = PlanningPapers::controlsDone((array) ($plan->controls ?? []));
        $memo = PlanningPapers::memoDone((array) ($plan->memo ?? []), $version !== null);
        if ($understanding['unexplained'] > 0) {
            $blockers[] = ['FLUCTUATIONS_UNEXPLAINED', 'understanding', ['count' => $understanding['unexplained']], true];
        }
        if (in_array('dates_order', $memo['missing'], true)) {
            $blockers[] = ['MEMO_DATES_ORDER', 'planning_memo', [], false];
        }

        // 1a, 10a, 14a, 15 (2026-12-08): the acceptance and independence, the journal entries, the partner's review, the closure.
        $members = app(\App\Services\Access\Team::class)->present($company);
        $accEqr = (array) (($plan->acceptance_review ?? [])['eqr'] ?? []);
        $acc = AcceptanceReview::done((array) ($plan->acceptance_review ?? []), $members, null,
            AcceptanceReview::annualOf(array_merge(array_column($members, 'user_id'), ! empty($accEqr['user_id']) ? [(int) $accEqr['user_id']] : []), $year));
        if ($acc['declined']) {
            $blockers[] = ['ACCEPTANCE_DECLINED', 'independence', [], false];
        }
        if ($acc['not_independent'] !== []) {
            $blockers[] = ['MEMBER_NOT_INDEPENDENT', 'independence', ['names' => implode('، ', $acc['not_independent'])], false];
        }
        $jr = JournalTesting::done((array) ($plan->journals ?? []));
        if ($jr['untested'] > 0) {
            $blockers[] = ['JOURNALS_UNTESTED', 'journals', ['count' => $jr['untested']], false];
        }
        if ($jr['started'] && ($plan->journals['completeness']['complete'] ?? null) === false) {
            $blockers[] = ['JOURNAL_NOT_COMPLETE', 'journals', [], true];
        }
        $pr = PartnerReview::done((array) ($plan->partner_review ?? []), $acc['eqr_user']);
        if ($pr['open_questions'] > 0) {
            $blockers[] = ['PARTNER_QUESTIONS_OPEN', 'partner_review', ['count' => $pr['open_questions']], false];
        }
        if (in_array('eqr', $pr['missing'], true)) {
            $blockers[] = ['EQR_NOT_CLEARED', 'partner_review', [], false];
        }
        $archived = ! empty($plan->closure['closed_at']);   // not $closed: that one counts the closed requests (2026-12-21: the requirements step could never be complete)

        // 2026-12-29: the Qawaem filing of this report (MciExportController keeps the downloads and the filings on the client).
        $ofReport = fn (string $k) => $report === null ? [] : array_values(array_filter((array) (($company->profile ?? [])[$k] ?? []), fn ($e) => ($e['report_id'] ?? null) === $report->id));
        $mciFiled = $ofReport('mci_submissions');
        $mciStarted = $mciFiled !== [] || $ofReport('mci_exports') !== [];

        $work = [
            'acceptance' => $acceptance,
            'independence' => [$acc['started'], $acc['complete'], false],
            'journals' => [$jr['started'], $jr['complete'], false],
            'partner_review' => [$pr['started'], $pr['complete'], false],
            'archive' => [$archived, $archived, false],
            'qawaem' => [$mciStarted, $mciFiled !== [], false],
            'trial_balance' => [$run !== null, $run !== null, false],
            'prior' => $prior,
            'classification' => [$run !== null, $run !== null && $unclassified === 0, false],
            'understanding' => [$understanding['started'], $understanding['complete'], false],
            'controls' => [$controls['started'], $controls['complete'], false],
            'risks' => [$risks->isNotEmpty(), $risks->isNotEmpty() && $suggested === 0, false],
            'materiality' => [! empty($plan->materiality), $version !== null, false],
            'planning_memo' => [$memo['started'], $memo['complete'], false],
            'procedures' => $procedures,
            'requirements' => [$requests->isNotEmpty(), $requests->isNotEmpty() && $closed === $requests->count(), $awaited > 0],
            // Done with a paper prepared, or every one of them said not to apply (each with its reason).
            'papers' => [$papers->isNotEmpty() || $notApplicable->contains('kind', 'paper'), $papers->isNotEmpty() || $notApplicable->where('kind', 'paper')->count() >= self::paperCount('paper'), false],
            'recalc' => [$recalc->isNotEmpty() || $notApplicable->contains('kind', 'recalc'), $recalc->isNotEmpty() || $notApplicable->where('kind', 'recalc')->count() >= self::paperCount('recalc'), false],
            'sampling' => [$samples !== [], $samples !== [] && $untested === 0 && $reassess === 0 && $undecided === 0, false],
            'findings' => [$findings->isNotEmpty(), $findings->isNotEmpty() && $openFindings === 0, false],
            'adjustments' => [$entries->isNotEmpty() || $summary['count'] > 0, $undecided === 0, false],
            'zakat' => [$zakat, $zakat && $undecided === 0 && ! $ownersUnknown, false],
            // 2026-12-11 (تقرير الفحص): the statements are «done» only when nothing stops them — no error, no «[ناقص]» left in
            // the notes, no missing figure, nothing pending — and the misstatements decided and the zakat step done too (both feed the statements).
            // Before, a report that merely existed and wasn't stale showed «مكتمل» with zakat not started and the notes incomplete.
            'statements' => [$report !== null, $report !== null && ! $stale && $zakat && $undecided === 0 && ! $ownersUnknown && $this->cachedStops($company, $year, $report) === [], false],
            'completion' => [$completion !== [], $answered === 3, false],
            // The release's work: the opinion chosen (the preparer signs it, the partner approves it, then it is issued).
            'release' => [$release !== [], isset($release['opinion']), false],
        ];
        $j = fn ($v) => sha1(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
        $hash = [
            'acceptance' => $j([$company->name_ar, $company->name_en, $company->client_name, $company->period_start, $company->period_end, $company->profile['registration'] ?? null, $company->profile['articles'] ?? null]),
            'independence' => $j($plan->acceptance_review),
            'journals' => $j(array_diff_key((array) ($plan->journals ?? []), array_flip(['read_at', 'read_by']))),
            'partner_review' => $j($plan->partner_review),
            'archive' => $j($plan->closure),
            'qawaem' => $j(array_map(fn ($e) => [$e['id'] ?? null, $e['version'] ?? null, $e['submitted_on'] ?? null], $mciFiled)),
            'trial_balance' => $j($run?->id),
            'prior' => $j([$report?->id, $report?->prior_figures]),
            'classification' => $j([$run?->id, $run?->updated_at?->toIso8601String()]),
            'understanding' => $j($plan->understanding),
            'controls' => $j($plan->controls),
            'planning_memo' => $j([$plan->memo, $version?->id]),
            'risks' => $j($risks->map(fn ($r) => [$r->id, $r->status, $r->updated_at?->toIso8601String()])->values()),
            'materiality' => $j([$version?->id, $plan->materiality]),
            'procedures' => $j([$plan->procedures, $accepted->map(fn ($r) => [$r->id, $r->procedures])->values()]),
            'requirements' => $j($requests->map(fn ($r) => [$r->id, $r->status])->values()),
            // (Without a paper said not to apply, the hash is as it was: the sign-offs given before stand.)
            'papers' => $j(($na = $notApplicable->where('kind', 'paper')->map(fn ($p) => [$p->key, $p->not_applicable['reason'] ?? null])->values()->all()) === [] ? $papers->max('updated_at') : [$papers->max('updated_at'), $na]),
            'recalc' => $j(($na = $notApplicable->where('kind', 'recalc')->map(fn ($p) => [$p->key, $p->not_applicable['reason'] ?? null])->values()->all()) === [] ? $recalc->max('updated_at') : [$recalc->max('updated_at'), $na]),
            'sampling' => $j([$plan->sampling, $version?->id]),
            'findings' => $j([$findings->count(), $findings->max('updated_at')]),
            'adjustments' => $j([$entries->map(fn ($e) => [$e->id, $e->status, $e->updated_at?->toIso8601String()])->values(), $summary['fingerprint']]),
            'zakat' => $j($report?->zakat_tax),
            // What the statements are made of (2026-12-21, the demo's full cycle: the report's `updated_at` was here, and the final
            // version, the AI's review or a status voided the approved statements though not a figure moved): the report's own
            // content without its status, dates and the AI's review, and the entries posted into the trial balance.
            'statements' => $j([$report === null ? null : array_diff_key($report->getAttributes(), array_flip(['status', 'finalized_at', 'last_computed_at', 'updated_at',
                'created_at', 'ai_review', 'prior_upload'])), $entries->map(fn ($e) => [$e->id, $e->status, $e->updated_at?->toIso8601String()])->values()]),
            'completion' => $j($completion),
            'release' => $j(array_diff_key($release, array_flip(['issued_at', 'issued_by', 'issued_name', 'snapshot']))),
        ];

        return ['work' => $work, 'hash' => $hash, 'blockers' => $blockers, 'version' => $version,
            'summary' => ['report_id' => $report?->id, 'run_id' => $run?->id, 'materiality_version' => $version?->version, 'overall' => $version?->overall,
                'performance' => $version?->performance, 'misstatements' => $summary,
                'risks' => ['total' => $risks->count(), 'suggested' => $suggested, 'significant' => $accepted->where('is_significant', true)->count()],
                'entries' => ['total' => $entries->count(), 'undecided' => $undecided], 'requests_awaited' => $awaited, 'unclassified' => $unclassified]];
    }

    /** Each step's tab in the front end's audit file (/files/{id}?phase=…&tab=…), as its features/files/phases.ts has them. */
    public const APP_TABS = [
        'acceptance' => ['acceptance', 'client'], 'trial_balance' => ['data_intake', 'trial_balance'], 'prior' => ['data_intake', 'prior'],
        'classification' => ['data_intake', 'classification'], 'materiality' => ['planning', 'materiality'], 'risks' => ['planning', 'risks'],
        'procedures' => ['planning', 'program'], 'sampling' => ['planning', 'sampling'],
        'understanding' => ['planning', 'understanding'], 'controls' => ['planning', 'controls'], 'planning_memo' => ['planning', 'memo'], 'requirements' => ['fieldwork', 'requests'],
        'papers' => ['fieldwork', 'papers'], 'recalc' => ['fieldwork', 'papers'], 'findings' => ['fieldwork', 'findings'],
        'adjustments' => ['completion', 'misstatements'], 'zakat' => ['completion', 'zakat'], 'statements' => ['completion', 'statements'],
        'completion' => ['completion', 'checklist'], 'release' => ['reporting', 'opinion'],
        'independence' => ['acceptance', 'acceptance'], 'journals' => ['fieldwork', 'journals'], 'partner_review' => ['reporting', 'partner'],
        'archive' => ['reporting', 'archive'], 'qawaem' => ['reporting', 'qawaem'],
    ];

    /**
     * A step's page: over the API the front end's tab (B6: the pages' links sent it to its home page), else the Blade page.
     * (The status is kept per request, so an API request and a page never share one.)
     */
    private function link(Company $company, int $year, string $key): string
    {
        if (request()->is('api/*')) {
            return self::appLink($company->id, $year, $key);
        }
        $route = self::steps()[$key]['route'];

        return route($route, ['company' => $company, 'year' => $year]);
    }

    /** The front end's audit file at a step: {FRONTEND_URL}/files/{id}?year=…&phase=…&tab=… */
    public static function appLink(string $companyId, int $year, ?string $key = null): string
    {
        $q = ['year' => $year];
        if ($key !== null && isset(self::APP_TABS[$key])) {
            [$q['phase'], $q['tab']] = self::APP_TABS[$key];
        }

        return rtrim((string) config('app.frontend_url'), '/').'/files/'.$companyId.'?'.http_build_query($q);
    }

    /**
     * Signs a step (or takes the sign-off back). The preparer signs a step whose work is done; the reviewer after the preparer,
     * someone else, with no note of the step open; the partner approves the release once nothing blocks it.
     *
     * @return ?string the reason it can't be signed (a key of engagement.sign_errors), null when done
     */
    /** The fields of a refusal of sign() (what is missing, why the report stops it), for signMessage(). */
    private array $refusal = [];

    /** A refusal of sign() in words, with what it names (the missing fields, the report's errors). */
    public function signMessage(string $code): string
    {
        return __("engagement.sign_errors.{$code}", self::named($this->refusal, app()->getLocale()));
    }

    /** A message's params in a language: a `step` key as the step's name, `fields` as the fields' names, `reasons` as words. */
    private static function named(array $params, string $lang): array
    {
        if (isset($params['step'])) {
            $params['step'] = __("engagement.steps.{$params['step']}", [], $lang);
        }
        if (isset($params['fields']) && is_array($params['fields'])) {
            $params['fields'] = implode($lang === 'ar' ? '، ' : ', ', array_map(fn ($f) => __("engagement.fields.{$f}", [], $lang), $params['fields']));
        }
        if (isset($params['reasons']) && is_array($params['reasons'])) {
            $params['reasons'] = implode($lang === 'ar' ? '، ' : ', ', array_map(fn ($r) => __("statements.blocking.{$r['reason']}", [], $lang).' ('.$r['count'].')', $params['reasons']));
        }

        return $params;
    }

    /** What the acceptance step still needs of the client's file (FE-22): the details, the registration, the articles. */
    public static function acceptanceMissing(Company $company): array
    {
        $missing = [];
        foreach (['name_ar', 'name_en', 'client_name', 'client_email'] as $f) {
            if (trim((string) $company->{$f}) === '') {
                $missing[] = $f;
            }
        }
        if (! $company->period_start || ! $company->period_end) {
            $missing[] = 'period';
        }
        if (empty($company->profile['registration']['file'])) {
            $missing[] = 'registration';
        }
        if (empty($company->profile['articles']['partners']) && $company->articlesRequired() !== false) {
            $missing[] = 'articles';
        }

        return $missing;
    }

    /** The office lets one person prepare and review (BK-13: a small office); recorded on each such sign-off. */
    public static function singlePerson(Company $company): bool
    {
        return (bool) (\App\Models\Office::find($company->office_id)?->profile['single_person_signoff'] ?? false);
    }

    /**
     * The report's own stops on the statements' and the zakat's sign-off (BK-17): errors, missing inputs and figures, and
     * what still waits for the user (movement suggestions, mappings). Warnings don't stop a sign-off (a final version needs
     * them acknowledged). Empty without a report.
     *
     * @return list<array{reason: string, count: int}>
     */
    /**
     * The report's stops, kept a day per version of the report (its id, last change, run and acknowledgements, and the
     * company's last change): the status is built for every file on the home page, and building the statements is not cheap.
     *
     * @return list<array{reason: string, count: int}>
     */
    private function cachedStops(Company $company, int $year, FinancialReport $report): array
    {
        $version = sha1(json_encode([$report->id, $report->updated_at?->toIso8601String(), $report->run_result_hash,
            $report->acknowledgements, $company->updated_at?->toIso8601String()]));
        try {
            // Unlike the sign-off (reportStops), a warning not yet acknowledged keeps the step from «done» too (useful lives
            // entered as rates, a negative balance): the preparer looks at it, acknowledges it or fixes it, then it's done.
            return \Illuminate\Support\Facades\Cache::remember("engagement:stops:{$report->id}:{$version}", 86400, function () use ($report) {
                if ($report->run === null) {
                    return [];
                }

                return array_values(array_map(fn ($b) => ['reason' => $b['reason'], 'count' => $b['count']],
                    app(\App\Services\Statements\ReportStatements::class)->build($report)['blocking']));
            });
        } catch (\Throwable) {
            // A report that cannot be built is not done.
            return [['reason' => 'errors', 'count' => 1]];
        }
    }

    public function reportStops(Company $company, int $year): array
    {
        $report = \App\Services\Audit\Materiality::report($company, $year);
        if ($report === null || $report->run === null) {
            return [];
        }
        $blocking = app(\App\Services\Statements\ReportStatements::class)->build($report)['blocking'];

        return array_values(array_map(fn ($b) => ['reason' => $b['reason'], 'count' => $b['count']],
            array_filter($blocking, fn ($b) => $b['reason'] !== 'warnings_unacknowledged')));
    }

    public function sign(Company $company, int $year, string $key, string $role, User $user, bool $off = false, ?string $reason = null): ?string
    {
        $this->refusal = [];
        $s = $this->step($company, $year, $key);
        $existing = EngagementSignoff::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('step_key', $key);
        if ($off) {
            // Taking a sign-off back takes back the ones after it in the chain (2026-12-27: the office's review positions too).
            $order = array_column(\App\Services\Access\SignChain::chain($company), 'role');
            $at = array_search($role, $order, true);
            $roles = $role === 'prepared'
                ? (clone $existing)->pluck('role')->all()
                : ($at !== false ? array_slice($order, $at) : [$role]);
            $gone = (clone $existing)->whereIn('role', $roles)->get();
            if ($gone->isEmpty()) {
                return null;
            }
            // 2026-12-13 (خطة 9/10، البند 1): reopening a signed step. Only before the report is issued (after it, the file
            // isn't changed silently: later events are recorded and assessed); by someone who may give that sign-off or
            // gave it; with a written reason; and the audit manager told by a review note on the step.
            if (! empty(AuditPlan::of($company, $year)->release['issued_at'])) {
                return 'reopen_after_release';
            }
            $reason = trim((string) $reason);
            if ($reason === '') {
                return 'reopen_reason';
            }
            $own = $gone->every(fn ($g) => (int) $g->user_id === (int) $user->id);
            if (! $own && ! $user->isAdmin() && app(\App\Services\Access\Team::class)->refusal($company, $gone->sortByDesc(fn ($g) => \App\Services\Access\Team::SIGN_RANK[$g->role] ?? 0)->first()->role, $user) !== null) {
                return 'reopen_not_allowed';
            }
            (clone $existing)->whereIn('role', $roles)->delete();
            \App\Models\AuditLog::record($company, $year, 'unsign', 'step', $key, $gone->map->only(['role', 'user_name'])->all(), ['reason' => $reason]);
            $names = $gone->map(fn ($g) => ($g->title ?: __("engagement.roles.{$g->role}", [], 'ar')).' ('.$g->user_name.')')->implode('، ');
            ReviewNote::create(['office_id' => $company->office_id, 'company_id' => $company->id, 'year' => $year, 'step_key' => $key,
                'text' => "أُعيد فتح الخطوة بعد توقيعها، وأُلغي توقيع: {$names}. المبرر: {$reason}", 'raised_by' => $user->id]);
            $this->forget($company, $year);

            return null;
        }
        $checks = array_column(\App\Services\Access\SignChain::checks($company), 'role');
        if (! in_array($role, EngagementSignoff::ROLES, true) && ! in_array($role, $checks, true)) {
            return 'unknown_role';
        }
        // B3: the user's role caps the sign-off; a file with a team is signed by its members, each up to their team role.
        if (($refused = app(\App\Services\Access\Team::class)->refusal($company, $role, $user)) !== null) {
            return $refused;
        }
        if ($s['locked'] && config('engagement.enforce_locks')) {
            return 'locked';
        }
        $preparer = $s['signoffs']['prepared'] ?? null;
        $samePerson = false;
        if ($role === 'prepared') {
            // The report's errors first: they are what keeps the statements (and the zakat) from complete, and the preparer is told
            // which and how many, not only that the step isn't done.
            if (in_array($key, ['statements', 'zakat'], true) && ($stops = $this->reportStops($company, $year)) !== []) {
                $this->refusal = ['reasons' => $stops];

                return 'report_blocked';
            }
            if (! $s['complete']) {
                if ($key === 'acceptance' && ($missing = self::acceptanceMissing($company)) !== []) {
                    $this->refusal = ['fields' => $missing];

                    return 'not_complete_fields';
                }

                return 'not_complete';
            }
            // The step's own blockers (what it rests on is the lock's, checked above).
            $hard = array_filter($this->blockersOf($company, $year, $key), fn ($b) => ! $b['soft']
                && ! in_array($b['code'], ['NOTES_BLOCK_RELEASE', 'STEP_NOT_DONE', 'MATERIALITY_NOT_APPROVED'], true));
            if ($key !== 'release' && $hard !== []) {
                return 'blocked';
            }
        } else {
            if ($preparer === null || ! $preparer['valid']) {
                return 'not_prepared';
            }
            if ((int) $preparer['user_id'] === (int) $user->id) {
                if (! self::singlePerson($company)) {
                    return 'same_person';
                }
                $samePerson = true;   // allowed by the office, and said so in the log
            }
            if ($s['open_notes'] > 0) {
                return 'notes_open';
            }
            // 2026-12-27: the office's chain: every reviewing position on the team signs, in order, before «reviewed».
            $before = $role === 'reviewed' || $role === 'approved' ? $checks : array_slice($checks, 0, max(0, (int) array_search($role, $checks, true)));
            foreach ($before as $c) {
                if (! ($s['signoffs'][$c]['valid'] ?? false)) {
                    $this->refusal = ['position' => collect(\App\Services\Access\SignChain::checks($company))->firstWhere('role', $c)['title'] ?? ''];

                    return 'checks_pending';
                }
            }
            if ($role === 'approved') {
                if ($key !== 'release') {
                    return 'partner_release_only';
                }
                if (array_filter($this->blockersOf($company, $year, 'release'), fn ($b) => ! $b['soft']) !== []) {
                    return 'blocked';
                }
            }
        }
        EngagementSignoff::withoutGlobalScopes()->updateOrCreate(['company_id' => $company->id, 'year' => $year, 'step_key' => $key, 'role' => $role],
            ['office_id' => $company->office_id, 'user_id' => $user->id, 'user_name' => $user->name,
                'title' => \App\Services\Access\SignChain::titleFor($company, $user, $role), 'content_hash' => $s['hash'], 'signed_at' => now()]);
        \App\Models\AuditLog::record($company, $year, 'sign', 'step', $key, null, ['role' => $role, 'hash' => $s['hash']] + ($samePerson ? ['same_person' => true] : []));
        // The preparer signing the classification approves it for the memory too (B4): its AI answers are remembered.
        if ($key === 'classification' && $role === 'prepared' && ($runId = $this->status($company, $year)['facts']['run_id'] ?? null)
            && ($run = \App\Models\ClassificationRun::find($runId)) && $run->memory_candidates) {
            app(\App\Services\ClassificationCache::class)->approveRun($run);
        }
        $this->forget($company, $year);

        return null;
    }

    /** The year of the client's engagement asked for (`?year=`), else the client's period year. */
    public static function year(\Illuminate\Http\Request $request, Company $company): int
    {
        $y = (int) $request->input('year', 0);

        return $y >= 2000 && $y <= 2100 ? $y : ($company->periodYear() ?? now()->year - 1);
    }
}
