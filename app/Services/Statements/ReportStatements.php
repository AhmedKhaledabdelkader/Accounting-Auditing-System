<?php

namespace App\Services\Statements;

use App\Models\FinancialReport;

/**
 * A report's statements: its run, its own part, its prior-year comparatives, and its notes (the API state and the
 * preview read this). Plus whether it can be final (PR 12, Q20): each check keyed and its acknowledgement, and what
 * blocks a final version.
 */
final class ReportStatements
{
    public function __construct(private CurrentYearStatements $statements, private PriorYearResolver $prior, private ReportChecks $checks,
        private NotesBuilder $notes, private ReportIntake $intake, private ReportSource $source)
    {
    }

    /** @param array $options replaces parts of the report's own data (e.g. inputs being validated, `notes` choices) */
    public function build(FinancialReport $report, array $options = []): array
    {
        $options = $options + $report->statementOptions() + ['notes' => $report->notes ?? []];
        // What the loans' recalculation leaves after 12 months: the current portion is offered from it, never taken by itself.
        $options += ['loans_non_current' => $report->company_id !== null && $report->period_end !== null
            ? \App\Services\WorkingPapers\PaperMaker::loansNonCurrent($report->company_id, (int) $report->period_end->format('Y')) : null];
        $prior   = $this->prior->resolve($report);
        $built   = $this->statements->build($report->run, $report->template_version, $options + ['prior' => $prior]);
        $built['checks'] = [...$built['checks'], ...$this->checks->period($report->period_start, $report->period_end,
            $report->comparative_start, $report->comparative_end, $options['inputs']['approval.date'] ?? null),
            ...$this->checks->priorFileTotals($prior['file_totals'] ?? [], $built['statements'], ($report->prior_figures['expenses_shown_positive'] ?? false) === true, new LineCatalogue($report->template_version)),
            ...$this->checks->chargesPresentedApart($prior, $built['statements'])];

        // Profit or loss in a label by its figures' sign (R11 keeps last year's lines, not a wrong sign).
        $built = ProfitLossWording::apply($built);
        // 2026-12-13 (تقرير الفحص): a limited liability company's balance sheet says «حقوق الشركاء», as its approved statements do.
        if (($report->company?->legal_form ?? 'llc') === 'llc') {
            $built['statements']['financial_position'] = array_map(fn ($r) => isset($r['label_ar'])
                ? ['label_ar' => str_replace('حقوق الملكية', 'حقوق الشركاء', $r['label_ar'])] + $r : $r, $built['statements']['financial_position']);
        }

        // Notes (PR 11): visibility, numbers, wording, their questions and checks; the statements' note column.
        $notes = $this->notes->build($report, $built, $options['inputs'], $options['notes']);
        $built['notes']           = $notes['notes'];
        $built['narrative']       = $notes['narrative'];
        $built['going_concern']   = $notes['going_concern'];
        $built['zakat_base']      = $notes['zakat_base'];
        $built['intake']          = [...$built['intake'], ...$notes['intake']];
        $built['required_inputs'] = $this->intake->requiredMissing($built['intake']);
        $built['checks']          = [...$built['checks'], ...$notes['checks'], ...$this->checks->inputs($notes['intake'], [], []),
            ...$this->checks->runChanged($report->run_result_hash, $this->source->hash($report->run))];
        $built['missing']         = [...$built['missing'], ...$notes['missing']];
        $codes = [];
        foreach ($notes['checks'] as $c) {
            // The going-concern paragraph is added by itself (nothing to fix): no red mark on the line.
            if ($c['line_key'] !== null && $c['code'] !== 'going_concern_indicator') {
                $codes[$c['line_key']][$c['code']] = true;
            }
        }
        foreach (['financial_position', 'comprehensive_income'] as $statement) {
            $built['statements'][$statement] = array_map(fn ($r) => $r['type'] === 'line'
                ? ['note' => $notes['references'][$r['key']] ?? null, 'check_codes' => array_values(array_unique([...$r['check_codes'], ...array_keys($codes[$r['key']] ?? [])]))] + $r
                : $r, $built['statements'][$statement]);
        }

        $acknowledged = array_column($report->acknowledgements ?? [], null, 'key');
        foreach ($built['checks'] as $i => $c) {
            $key = ReportChecks::key($c);
            // An answer to confirm is never acknowledged away: saving it is the confirmation.
            $built['checks'][$i] = ['key' => $key] + $c + ['acknowledged' => $c['severity'] === 'warning' && $c['code'] !== 'input_to_confirm' && isset($acknowledged[$key])];
        }
        // The company's currency (2026-12-08): the notes' wording in riyals put in it (nothing changes for SAR).
        $built['currency'] = \App\Support\Currency::normalize($report->company?->currency);
        if ($built['currency'] !== 'SAR') {
            array_walk_recursive($built['notes'], function (&$v) use ($built) {
                if (is_string($v)) {
                    $v = \App\Support\Currency::localize($v, $built['currency']);
                }
            });
        }
        $built['comparative_gaps'] = self::comparativeGaps($built, $report->comparative_statuses ?? []);
        $built['blocking'] = $this->blocking($built);

        return $built;
    }

    /** The cash flow statement's missing figures: this year's (no opening balance sheet) and last year's. */
    public const CASH_FLOW_KEYS = ['cash_flows', 'comparative.cash_flows'];

    /**
     * The comparative cells left empty and the cash flow statement's years not prepared, each with its status if given
     * (`not_applicable`, or `missing` with its reason). A statement whose comparative can't be shown at all is the missing
     * figures' (its source first), not cell by cell.
     *
     * @param list<array{key: string, status: string, reason: ?string}> $statuses
     * @return list<array{key: string, kind: string, statement: string, label_ar: string, status: ?string, reason: ?string}>
     */
    public static function comparativeGaps(array $built, array $statuses): array
    {
        $given = array_column($statuses, null, 'key');
        $whole = array_column($built['missing'], 'key');
        $out = [];
        foreach (['financial_position', 'comprehensive_income', 'cash_flows'] as $statement) {
            if (in_array("comparative.{$statement}", $whole, true) || ($statement === 'cash_flows' && in_array('cash_flows', $whole, true))) {
                continue;
            }
            foreach ($built['statements'][$statement] ?? [] as $r) {
                $f = $r['comparative'] ?? null;
                if (($r['type'] ?? null) === 'line' && $f instanceof Figure && $f->isMissing()) {
                    $key = "{$statement}:{$r['key']}";
                    $out[] = ['key' => $key, 'kind' => 'cell', 'statement' => $statement, 'label_ar' => (string) ($r['label_ar'] ?? $r['key']),
                        'status' => $given[$key]['status'] ?? null, 'reason' => $given[$key]['reason'] ?? null];
                }
            }
        }
        foreach (self::CASH_FLOW_KEYS as $key) {
            if (in_array($key, $whole, true)) {
                $out[] = ['key' => $key, 'kind' => 'cash_flows', 'statement' => 'cash_flows', 'label_ar' => __("statements.gaps.{$key}", [], 'ar'),
                    'status' => $given[$key]['status'] ?? null, 'reason' => $given[$key]['reason'] ?? null];
            }
        }

        return $out;
    }

    /** The notes' paragraphs and table cells still reading «[ناقص]» (an edited paragraph too: its text is the user's). */
    public static function missingTexts(array $notes): int
    {
        $n = 0;
        $has = fn ($v) => is_string($v) && str_contains($v, NarrativeRenderer::MISSING);
        foreach ($notes as $note) {
            if (! ($note['visible'] ?? true)) {
                continue;
            }
            foreach ($note['blocks'] ?? [] as $b) {
                if (($b['type'] ?? null) === 'text') {
                    $n += $has($b['text_ar'] ?? null) ? 1 : 0;
                    continue;
                }
                array_walk_recursive($b, function ($v) use (&$n, $has) {
                    $n += $has($v) ? 1 : 0;
                });
            }
        }

        return $n;
    }

    /**
     * What stops a final version (Q20): errors, warnings not acknowledged, missing figures (a final never shows
     * «[ناقص]»), and anything still pending: movement suggestions and account mappings waiting for the user.
     *
     * @return list<array{reason: string, label_ar: string, count: int, label: string}> `label` in the request's language
     */
    private function blocking(array $built): array
    {
        $gaps = $built['comparative_gaps'];
        $cashFlow = array_filter($gaps, fn ($g) => $g['kind'] === 'cash_flows');
        $counts = [
            'errors'                  => count(array_filter($built['checks'], fn ($c) => $c['severity'] === 'error')),
            'warnings_unacknowledged' => count(array_filter($built['checks'], fn ($c) => $c['severity'] === 'warning' && ! $c['acknowledged'])),
            // The cash flow statement is its own gate (below): not counted twice.
            'missing'                 => count(array_filter($built['missing'], fn ($m) => ! in_array($m['key'], self::CASH_FLOW_KEYS, true))),
            // Release gates (2026-12-08): no «[ناقص]» left in any text of the notes; no comparative cell empty without its
            // status; the cash flow statement complete for both years, or why it does not apply.
            'missing_text'            => self::missingTexts($built['notes'] ?? []),
            'comparative_unexplained' => count(array_filter($gaps, fn ($g) => $g['kind'] === 'cell' && $g['status'] === null)),
            'cash_flows_incomplete'   => count(array_filter($cashFlow, fn ($g) => $g['status'] !== 'not_applicable')),
            'pending_suggestions'     => count(array_filter($built['suggestions'], fn ($s) => $s['status'] === 'pending')),
            'pending_mappings'        => count(array_filter($built['mapping']['rows'], fn ($r) => $r['status'] === 'pending_confirmation')),
        ];
        $out = [];
        foreach (array_filter($counts) as $reason => $count) {
            $out[] = ['reason' => $reason, 'label_ar' => __("statements.blocking.{$reason}", [], 'ar'), 'count' => $count, 'label' => __("statements.blocking.{$reason}")];
        }

        return $out;
    }
}
