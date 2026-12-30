<?php

namespace App\Services\Engagement;

use App\Models\AuditLog;
use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Closing and archiving a client's year (ISA 230.14–16, ISQM 1; 2026-12-08: «إقفال الملف والأرشفة»).
 *
 * The checklist is the file's own state: the report issued, every step done, every step the preparer signs reviewed, no
 * review note open, the partner's review concluded. The file is assembled within 60 days of the report's date (said; late
 * is recorded, not refused). Closed by a partner of the file: from then on the year is read only (App\Http\Middleware\
 * EnsureFileOpen refuses every change, 423 FILE_CLOSED); a later addition is an amendment (who, when, why: ISA 230.16), never
 * a change. Saved on the plan's `closure`: {closed_at, closed_by, closed_name, deadline, late, checklist, amendments: [...]}.
 */
final class FileClosure
{
    public const ASSEMBLY_DAYS = 60;

    public function __construct(private readonly Engagement $engagement) {}

    /** Whether the client's year is closed (cheap: one query on the plan). */
    public static function closed(string $companyId, int $year): bool
    {
        $closure = AuditPlan::withoutGlobalScopes()->where('company_id', $companyId)->where('year', $year)->value('closure');
        $closure = is_string($closure) ? json_decode($closure, true) : $closure;

        return ! empty($closure['closed_at']);
    }

    public function state(Company $company, int $year, User $user): array
    {
        $plan = AuditPlan::of($company, $year);
        $closure = (array) ($plan->closure ?? []);
        $checks = $this->checklist($company, $year, $plan);
        $issued = $plan->release['issued_at'] ?? null;
        $reportDate = $plan->release['report_date'] ?? ($issued ? substr($issued, 0, 10) : null);

        return [
            'year' => $year,
            'closed' => empty($closure['closed_at']) ? null : array_intersect_key($closure, array_flip(['closed_at', 'closed_name', 'deadline', 'late'])),
            'checklist' => $checks,
            'ready' => array_filter($checks, fn ($c) => ! $c['ok']) === [],
            'report_date' => $reportDate,
            'deadline' => $reportDate ? CarbonImmutable::parse($reportDate)->addDays(self::ASSEMBLY_DAYS)->toDateString() : null,
            'amendments' => array_values((array) ($closure['amendments'] ?? [])),
            'can_close' => app(\App\Services\Access\Team::class)->refusal($company, 'approved', $user) === null,
            'contents' => $this->contents($company, $year, $plan),
        ];
    }

    /** The checks before the file is closed, each with what is wrong and where. */
    public function checklist(Company $company, int $year, ?AuditPlan $plan = null): array
    {
        $plan ??= AuditPlan::of($company, $year);
        $s = $this->engagement->status($company, $year);
        $out = [];
        $add = function (string $key, bool $ok, string $detail = '', ?string $step = null) use (&$out, $s) {
            $out[] = ['key' => $key, 'ok' => $ok, 'detail' => $detail, 'step_key' => $step,
                'link' => $step ? (collect($s['steps'])->firstWhere('step_key', $step)['link'] ?? null) : null];
        };

        $add('report_issued', ! empty($plan->release['issued_at']), empty($plan->release['issued_at']) ? 'لم يُصدر تقرير المراجع بعد.' : '', 'release');
        // The statements the report is on, issued as a final version (2026-12-21, the demo's full cycle: the file was closed
        // with the report issued but no final version of the statements, so nothing the archive held was what was signed).
        $report = \App\Services\Audit\Materiality::report($company, $year);
        $final = $report !== null && \App\Models\FinancialReportVersion::where('report_id', $report->id)->where('kind', 'final')->exists();
        $add('final_version', $final, $final ? '' : 'لم يُصدر إصدار نهائي للقوائم المالية بعد.', 'statements');
        $notDone = array_values(array_filter($s['steps'], fn ($x) => ! in_array($x['step_key'], ['archive', 'qawaem'], true)
            && ! ($x['step_key'] === 'materiality' ? $x['status'] === 'approved' : in_array($x['status'], ['ready_for_review', 'approved'], true))));
        $add('steps_done', $notDone === [], $notDone === [] ? '' : 'خطوات لم تكتمل: '.implode('، ', array_map(fn ($x) => __("engagement.steps.{$x['step_key']}", [], 'ar'), $notDone)),
            $notDone[0]['step_key'] ?? null);
        $unreviewed = array_values(array_filter($s['steps'], fn ($x) => in_array($x['step_key'], (array) config('engagement.signed'), true) && $x['step_key'] !== 'release'
            && ! (($x['signoffs']['reviewed']['valid'] ?? false) || ($x['signoffs']['approved']['valid'] ?? false))));
        $add('steps_reviewed', $unreviewed === [], $unreviewed === [] ? '' : 'خطوات لم يوقّعها المراجع: '.implode('، ', array_map(fn ($x) => __("engagement.steps.{$x['step_key']}", [], 'ar'), $unreviewed)),
            $unreviewed[0]['step_key'] ?? null);
        $notes = array_sum(array_column($s['steps'], 'open_notes'));
        $add('notes_closed', $notes === 0, $notes > 0 ? 'ملاحظات مراجعة مفتوحة: '.$notes.'.' : '');
        $acc = AcceptanceReview::done((array) ($plan->acceptance_review ?? []), app(\App\Services\Access\Team::class)->present($company));
        $pr = PartnerReview::done((array) ($plan->partner_review ?? []), $acc['eqr_user']);
        $add('partner_review', $pr['complete'], $pr['complete'] ? '' : 'مراجعة الشريك النهائية لم تُستكمل.', 'partner_review');

        return $out;
    }

    /** What the archive holds: each part of the file and how much of it (the index of the archived file). */
    public function contents(Company $company, int $year, AuditPlan $plan): array
    {
        $s = $this->engagement->status($company, $year);
        $count = fn (string $model) => $model::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->count();
        $out = [];
        foreach ($s['steps'] as $x) {
            $out[] = ['step_key' => $x['step_key'], 'status' => $x['status'], 'prepared_by' => $x['prepared_by'], 'reviewed_by' => $x['reviewed_by'] ?? null,
                'approved_by' => $x['approved_by'] ?? null];
        }

        return ['steps' => $out, 'counts' => [
            'risks' => $count(\App\Models\AuditRisk::class),
            'findings' => $count(\App\Models\AuditFinding::class),
            'entries' => $count(\App\Models\AdjustingEntry::class),
            'misstatements' => $count(\App\Models\Misstatement::class),
            'review_notes' => $count(\App\Models\ReviewNote::class),
            'requests' => $count(\App\Models\DocumentRequest::class),
            'signoffs' => $count(\App\Models\EngagementSignoff::class),
            'log' => AuditLog::where('company_id', $company->id)->where('year', $year)->count(),
            'journal_entries_tested' => count((array) ($plan->journals['selected'] ?? [])),
        ]];
    }

    /** Closes the year: refused (a message key) unless every check passes. */
    public function close(Company $company, int $year, User $user): ?string
    {
        $plan = AuditPlan::of($company, $year);
        if (! empty($plan->closure['closed_at'])) {
            return null;   // closed already: nothing changes (a second click, another tab)
        }
        $checks = $this->checklist($company, $year, $plan);
        if (array_filter($checks, fn ($c) => ! $c['ok']) !== []) {
            return 'planning.closure.not_ready';
        }
        $state = $this->state($company, $year, $user);
        $late = $state['deadline'] !== null && now()->toDateString() > $state['deadline'];
        $plan->closure = ['closed_at' => now()->toIso8601String(), 'closed_by' => $user->id, 'closed_name' => $user->name, 'deadline' => $state['deadline'],
            'late' => $late, 'checklist' => array_column($checks, 'ok', 'key'), 'amendments' => []];
        $plan->updated_by = $user->id;
        $plan->save();
        AuditLog::record($company, $year, 'close', 'file', $plan->id, null, ['deadline' => $state['deadline'], 'late' => $late]);
        $this->engagement->forget($company, $year);

        return null;
    }

    /** An addition after the file was closed (ISA 230.16): its reason and what was added, by whom and when; nothing changed. */
    public function amend(Company $company, int $year, array $d, User $user): ?string
    {
        $plan = AuditPlan::of($company, $year);
        $closure = (array) ($plan->closure ?? []);
        if (empty($closure['closed_at'])) {
            return 'planning.closure.not_closed';
        }
        $closure['amendments'][] = ['id' => count((array) ($closure['amendments'] ?? [])) + 1, 'reason' => trim($d['reason']), 'description' => trim($d['description']),
            'by' => $user->name, 'user_id' => $user->id, 'at' => now()->toIso8601String()];
        $plan->closure = $closure;
        $plan->save();
        AuditLog::record($company, $year, 'amend', 'file', $plan->id, null, ['reason' => $d['reason']]);

        return null;
    }
}
