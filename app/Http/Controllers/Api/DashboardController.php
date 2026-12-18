<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditPlan;
use App\Models\AuditRisk;
use App\Models\Company;
use App\Models\EngagementMember;
use App\Models\FinancialReport;
use App\Models\ReviewNote;
use App\Models\User;
use App\Services\Access\Team;
use App\Services\Engagement\Engagement;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The home pages of the audit manager and the partner (2026-12-07; they were «قريبًا»): the office's audit files read off
 * their engagement status at once, the way each of them works.
 *
 * - manager: the files sent for my review (steps signed by the preparer and not reviewed), by priority (late, then due soon);
 *   the review notes I raised still open (answered ones wait for me to close them); the team's load (active files per member,
 *   and the files without a team); the files late on their planning memo's dates.
 * - partner: the files awaiting my approval (the release signed by the preparer), each with what still blocks it; the
 *   portfolio by phase; the uncorrected misstatements against the materiality of each file; the risks that need me (a
 *   significant risk with no test of details, misstatements above the materiality, a going-concern conflict).
 *
 * `mine=1`: only the files whose team I am on. A file is a client's year with statements (as /engagements), at most 100.
 */
class DashboardController extends Controller
{
    public const VIEWS = ['manager', 'partner'];

    /** A file due within this many days is «due soon». */
    public const DUE_SOON_DAYS = 14;

    public function show(Request $request, string $view, Engagement $engagement): JsonResponse
    {
        if (! in_array($view, self::VIEWS, true)) {
            return response()->json(['message' => __('planning.dashboard.view_unknown')], 404);
        }
        $request->validate(['mine' => ['nullable', 'boolean']]);
        $user = $request->user();
        $mine = $request->boolean('mine') ? array_flip(Team::filesOf($user)) : null;
        $files = $this->files($engagement, $mine);
        $today = CarbonImmutable::today();

        $body = $view === 'manager' ? $this->manager($files, $user, $today) : $this->partner($files, $today);
        // خطة 9/10 (البند 7): the exceptions awaiting a higher role's approval, across the files, for the manager and the partner.
        $exceptions = $this->exceptions($files);
        // خطة 9/10 (البند 7): the manager sees the high risks too (significant risks, an unanswered one, going concern).
        if ($view === 'manager') {
            $body['risks'] = $this->risks($files);
            $body['counts']['risks'] = count($body['risks']);
        }
        $body['exceptions'] = $exceptions;
        $body['counts']['exceptions_pending'] = count($exceptions);

        return response()->json(['view' => $view, 'mine' => $mine !== null, 'today' => $today->toDateString(), 'files' => count($files)] + $body);
    }

    /** The files with high risks: accepted significant risks, an unanswered significant risk, a going-concern conflict. */
    private function risks(array $files): array
    {
        $ids = array_map(fn ($f) => $f['company']->id, $files);
        if ($ids === []) {
            return [];
        }
        $significant = AuditRisk::whereIn('company_id', $ids)->where('status', AuditRisk::ACCEPTED)->where('is_significant', true)
            ->selectRaw('company_id, year, count(*) as n')->groupBy('company_id', 'year')->get()->keyBy(fn ($r) => $r->company_id.':'.$r->year);
        $out = [];
        foreach ($files as $f) {
            $why = [];
            foreach ($f['status']['blockers'] as $b) {
                if (in_array($b['code'], ['SIGNIFICANT_RISK_UNANSWERED', 'GOING_CONCERN_CONFLICT'], true)) {
                    $why[] = ['code' => $b['code'], 'message_ar' => $b['message_ar'], 'message_en' => $b['message_en'], 'link' => $b['link']];
                }
            }
            $sig = (int) ($significant->get($f['company']->id.':'.$f['year'])?->n ?? 0);
            if ($why !== [] || $sig > 0) {
                $out[] = $this->card($f) + ['significant_risks' => $sig, 'issues' => $why];
            }
        }
        usort($out, fn ($a, $b) => [count($b['issues']), $b['significant_risks']] <=> [count($a['issues']), $a['significant_risks']]);

        return $out;
    }

    /** The files' exceptions waiting for approval, oldest first, each with its file and a link to the audit program. */
    private function exceptions(array $files): array
    {
        $byFile = [];
        foreach ($files as $f) {
            $byFile[$f['company']->id.':'.$f['year']] = $f;
        }
        if ($byFile === [] || ! \Illuminate\Support\Facades\Schema::hasTable('engagement_exceptions')) {
            return [];
        }
        $titles = \App\Services\Audit\AuditProcedures::catalogue();
        $out = [];
        foreach (\App\Models\EngagementException::withoutGlobalScopes()->whereIn('company_id', array_map(fn ($f) => $f['company']->id, $files))
            ->where('status', 'pending')->orderBy('id')->limit(200)->get() as $e) {
            $f = $byFile[$e->company_id.':'.$e->year] ?? null;
            if ($f === null) {
                continue;
            }
            $out[] = $this->card($f) + ['exception_id' => $e->id, 'kind' => $e->kind, 'area' => $e->area, 'area_title' => $titles[$e->area]['title'] ?? $e->area,
                'area_code' => $titles[$e->area]['code'] ?? null, 'code' => $e->code, 'reason' => $e->reason, 'requested_name' => $e->requested_name,
                'requested_at' => $e->created_at?->toDateString()];
        }

        return $out;
    }

    /**
     * The files: the latest year of each client with statements, its status, its plan (the memo's dates, the release).
     *
     * @return list<array{company: Company, year: int, status: array, plan: AuditPlan}>
     */
    private function files(Engagement $engagement, ?array $mine): array
    {
        $pairs = [];
        foreach (FinancialReport::whereNotNull('company_id')->orderByDesc('updated_at')->get(['company_id', 'period_end']) as $r) {
            if ($mine !== null && ! isset($mine[$r->company_id])) {
                continue;
            }
            $pairs[$r->company_id] ??= (int) $r->period_end->format('Y');
            if (count($pairs) >= 100) {
                break;
            }
        }
        $companies = Company::whereIn('id', array_keys($pairs))->get()->keyBy('id');
        $plans = AuditPlan::whereIn('company_id', array_keys($pairs))->get()->keyBy(fn ($p) => $p->company_id.':'.$p->year);
        $out = [];
        foreach ($pairs as $id => $year) {
            if (($c = $companies->get($id)) === null) {
                continue;
            }
            $out[] = ['company' => $c, 'year' => $year, 'status' => $engagement->status($c, $year),
                'plan' => $plans->get("{$id}:{$year}") ?? new AuditPlan(['company_id' => $id, 'year' => $year])];
        }

        return $out;
    }

    private function card(array $f): array
    {
        return ['company_id' => $f['company']->id, 'name' => (string) $f['company']->name_ar, 'year' => $f['year'],
            'phase' => $f['status']['current_phase'], 'link' => Engagement::appLink($f['company']->id, $f['year'])];
    }

    /** The memo's report deadline and how it stands today: late, due_soon, on_time, none. */
    private function deadline(array $f, CarbonImmutable $today): array
    {
        $issued = ! empty($f['plan']->release['issued_at']);
        $date = $f['plan']->memo['dates']['report_deadline'] ?? null;
        if ($date === null || $issued) {
            return ['report_deadline' => $date, 'due' => $issued ? 'issued' : 'none', 'days' => null];
        }
        $days = (int) $today->diffInDays(CarbonImmutable::parse($date), false);

        return ['report_deadline' => $date, 'due' => $days < 0 ? 'late' : ($days <= self::DUE_SOON_DAYS ? 'due_soon' : 'on_time'), 'days' => $days];
    }

    private function manager(array $files, User $user, CarbonImmutable $today): array
    {
        $rank = ['late' => 0, 'due_soon' => 1, 'on_time' => 2, 'none' => 3, 'issued' => 4];
        $review = [];
        $late = [];
        foreach ($files as $f) {
            $steps = [];
            foreach ($f['status']['steps'] as $s) {
                $prepared = $s['signoffs']['prepared']['valid'] ?? false;
                $reviewed = ($s['signoffs']['reviewed']['valid'] ?? false) || ($s['signoffs']['approved']['valid'] ?? false);
                if ($prepared && ! $reviewed && $s['step_key'] !== 'release') {
                    $steps[] = ['step_key' => $s['step_key'], 'prepared_by' => $s['prepared_by'], 'at' => $s['signoffs']['prepared']['at'], 'open_notes' => $s['open_notes'], 'link' => $s['link']];
                }
            }
            $d = $this->deadline($f, $today);
            if ($steps !== []) {
                $review[] = $this->card($f) + $d + ['steps' => $steps, 'oldest' => min(array_column($steps, 'at'))];
            }
            $fieldworkEnd = $f['plan']->memo['dates']['fieldwork_end'] ?? null;
            $inField = in_array($f['status']['current_phase'], ['acceptance', 'data_intake', 'planning', 'fieldwork'], true);
            if ($d['due'] === 'late' || ($fieldworkEnd !== null && $inField && $fieldworkEnd < $today->toDateString())) {
                $late[] = $this->card($f) + $d + ['fieldwork_end' => $fieldworkEnd, 'fieldwork_late' => $fieldworkEnd !== null && $inField && $fieldworkEnd < $today->toDateString()];
            }
        }
        usort($review, fn ($a, $b) => [$rank[$a['due']], $a['days'] ?? PHP_INT_MAX, $a['oldest']] <=> [$rank[$b['due']], $b['days'] ?? PHP_INT_MAX, $b['oldest']]);
        usort($late, fn ($a, $b) => ($a['days'] ?? 0) <=> ($b['days'] ?? 0));

        // The notes I raised that are still open, the answered ones first (they wait for me).
        $ids = array_map(fn ($f) => $f['company']->id, $files);
        $names = collect($files)->mapWithKeys(fn ($f) => [$f['company']->id => (string) $f['company']->name_ar]);
        $notes = ReviewNote::whereIn('company_id', $ids)->where('raised_by', $user->id)->where('status', '!=', ReviewNote::CLOSED)->orderByDesc('updated_at')->limit(100)->get()
            ->map(fn (ReviewNote $n) => ['id' => $n->id, 'company_id' => $n->company_id, 'name' => $names[$n->company_id] ?? '', 'year' => $n->year, 'step_key' => $n->step_key,
                'text' => $n->text, 'status' => $n->status, 'response' => $n->response, 'age_days' => (int) $n->created_at?->diffInDays(now()),
                'link' => Engagement::appLink($n->company_id, (int) $n->year, $n->step_key)])
            ->sortBy(fn ($n) => $n['status'] === ReviewNote::ANSWERED ? 0 : 1)->values()->all();

        // The team's load: the active files (not issued) of each member, and the active files with no team.
        $active = array_values(array_filter($files, fn ($f) => empty($f['plan']->release['issued_at'])));
        $activeIds = array_map(fn ($f) => $f['company']->id, $active);
        $members = EngagementMember::whereIn('company_id', $activeIds)->with('user')->get();
        $load = [];
        foreach ($members as $m) {
            $load[$m->user_id] ??= ['user_id' => $m->user_id, 'name' => (string) $m->user?->name, 'files' => 0, 'preparer' => 0, 'reviewer' => 0, 'partner' => 0];
            $load[$m->user_id]['files']++;
            $load[$m->user_id][$m->team_role]++;
        }
        usort($load, fn ($a, $b) => $b['files'] <=> $a['files']);
        $withTeam = array_flip($members->pluck('company_id')->unique()->all());

        return [
            'counts' => ['to_review' => count($review), 'steps_to_review' => array_sum(array_map(fn ($r) => count($r['steps']), $review)),
                'my_open_notes' => count($notes), 'answered_notes' => count(array_filter($notes, fn ($n) => $n['status'] === ReviewNote::ANSWERED)), 'late' => count($late)],
            'to_review' => $review,
            'my_notes' => $notes,
            'team_load' => array_values($load),
            'unassigned' => array_values(array_map(fn ($f) => $this->card($f), array_filter($active, fn ($f) => ! isset($withTeam[$f['company']->id])))),
            'late' => $late,
        ];
    }

    private function partner(array $files, CarbonImmutable $today): array
    {
        $approve = [];
        $phases = array_fill_keys(array_merge((array) config('engagement.phases'), ['done']), 0);
        $misstatements = [];
        $attention = [];
        $ids = array_map(fn ($f) => $f['company']->id, $files);
        $significant = AuditRisk::whereIn('company_id', $ids)->where('status', AuditRisk::ACCEPTED)->where('is_significant', true)
            ->selectRaw('company_id, year, count(*) as n')->groupBy('company_id', 'year')->get()->keyBy(fn ($r) => $r->company_id.':'.$r->year);
        foreach ($files as $f) {
            $s = $f['status'];
            $phases[$s['current_phase'] ?? 'done']++;
            $release = collect($s['steps'])->firstWhere('step_key', 'release');
            $hard = array_values(array_filter($s['blockers'], fn ($b) => $b['step_key'] === 'release' && ! $b['soft']));
            if (($release['signoffs']['prepared']['valid'] ?? false) && ! ($release['signoffs']['approved']['valid'] ?? false)) {
                $approve[] = $this->card($f) + $this->deadline($f, $today) + ['opinion' => $f['plan']->release['opinion'] ?? null, 'prepared_by' => $release['prepared_by'],
                    'blockers' => array_map(fn ($b) => ['code' => $b['code'], 'message_ar' => $b['message_ar'], 'message_en' => $b['message_en'], 'link' => $b['link']], $hard)];
            }
            $m = $s['facts']['misstatements'] ?? [];
            $overall = $s['facts']['overall'] ?? null;
            if (($m['count'] ?? 0) > 0 || $overall !== null) {
                $misstatements[] = $this->card($f) + ['uncorrected' => (float) ($m['uncorrected'] ?? 0), 'corrected' => (float) ($m['corrected'] ?? 0), 'overall' => $overall,
                    'performance' => $s['facts']['performance'] ?? null, 'percent' => $overall ? round(($m['uncorrected'] ?? 0) * 100 / $overall, 1) : null,
                    'above' => (bool) ($m['above_materiality'] ?? false)];
            }
            $why = [];
            foreach ($s['blockers'] as $b) {
                // خطة 9/10 (البند 7): the partner sees independence too (a member not independent, the client declined).
                if (in_array($b['code'], ['SIGNIFICANT_RISK_UNANSWERED', 'MISSTATEMENTS_ABOVE_MATERIALITY', 'GOING_CONCERN_CONFLICT', 'MEMBER_NOT_INDEPENDENT', 'ACCEPTANCE_DECLINED', 'SAMPLE_DEVIATION_UNDECIDED'], true)) {
                    $why[] = ['code' => $b['code'], 'message_ar' => $b['message_ar'], 'message_en' => $b['message_en'], 'link' => $b['link']];
                }
            }
            $sig = (int) ($significant->get($f['company']->id.':'.$f['year'])?->n ?? 0);
            if ($why !== [] || $sig > 0) {
                $attention[] = $this->card($f) + ['significant_risks' => $sig, 'issues' => $why];
            }
        }
        usort($misstatements, fn ($a, $b) => [$b['above'], $b['percent'] ?? -1] <=> [$a['above'], $a['percent'] ?? -1]);
        usort($attention, fn ($a, $b) => [count($b['issues']), $b['significant_risks']] <=> [count($a['issues']), $a['significant_risks']]);

        return [
            'counts' => ['to_approve' => count($approve), 'ready_to_approve' => count(array_filter($approve, fn ($a) => $a['blockers'] === [])),
                'above_materiality' => count(array_filter($misstatements, fn ($m) => $m['above'])), 'attention' => count($attention)],
            'to_approve' => $approve,
            'by_phase' => array_map(fn ($k, $v) => ['phase' => $k, 'files' => $v], array_keys($phases), array_values($phases)),
            'misstatements' => $misstatements,
            'attention' => $attention,
        ];
    }
}
