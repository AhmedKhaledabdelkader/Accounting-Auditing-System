<?php

namespace App\Services\Statements;

use App\Support\Llm\ClassifierDriver;
use App\Support\Llm\Provider;
use App\Support\Llm\ToolCall;
use RuntimeException;

/**
 * A second look by the AI at the four statements (the accountant's request, 2026-12-06). PHP builds them: the financial
 * position and comprehensive income from the trial balance, the changes in equity on both, the cash flows on all three
 * and the trial balance. The AI is given what was built (each line as shown, both years, the trial balance's total per
 * line, the system's own checks) and checks the arithmetic and the links between them: it never changes a figure, it
 * only says what does not tie, in Arabic, for the accountant to look at. Kept on the report (`ai_review`) with the
 * fingerprint of what it saw, so a review of statements that changed since is shown as old.
 */
final class AiStatementsReview
{
    public const STATEMENTS = ['financial_position', 'comprehensive_income', 'changes_in_equity', 'cash_flows', 'trial_balance', 'cross'];

    public function __construct(private ClassifierDriver $driver) {}

    /** What the AI is given, and its fingerprint (a review of other figures is old). */
    public static function brief(array $built): array
    {
        // Whole riyals, as the statements are shown (the cash flow keeps its halalas inside; it is printed rounded).
        $amount = fn ($f) => $f === null ? null : (is_object($f) ? ($f->isMissing() ? 'missing' : (int) round($f->amount)) : (is_numeric($f) ? (int) round((float) $f) : $f));
        $out = [];
        foreach (['financial_position' => 'STATEMENT OF FINANCIAL POSITION', 'comprehensive_income' => 'STATEMENT OF COMPREHENSIVE INCOME',
            'cash_flows' => 'STATEMENT OF CASH FLOWS (indirect; inflows +, outflows −)'] as $key => $title) {
            $out[] = "## {$title} [{$key}]";
            $out[] = 'key | label | type | current year (as shown, whole riyals) | prior year';
            foreach ($built['statements'][$key] ?? [] as $i) {
                if (in_array($i['type'], ['line', 'total'], true)) {
                    $cur = $i['shown']['current'] ?? $amount($i['current'] ?? null);
                    $cmp = $i['shown']['comparative'] ?? $amount($i['comparative'] ?? null);
                    $out[] = "{$i['key']} | {$i['label_ar']} | {$i['type']} | ".json_encode($cur).' | '.json_encode($cmp);
                } elseif (($i['label_ar'] ?? '') !== '') {
                    $out[] = "-- {$i['label_ar']}";
                }
            }
            $out[] = '';
        }
        $soce = $built['statements']['changes_in_equity'] ?? null;
        if (is_array($soce) && isset($soce['columns'])) {
            $cols = array_column($soce['columns'], 'key');
            $out[] = '## STATEMENT OF CHANGES IN EQUITY [changes_in_equity] (columns: '.implode(', ', array_map(fn ($c) => "{$c['key']}={$c['label_ar']}", $soce['columns'])).')';
            foreach (['current' => 'current year', 'comparative' => 'prior year'] as $scope => $name) {
                if (! is_array($soce[$scope] ?? null)) {
                    continue;
                }
                $out[] = "### {$name}";
                foreach ($soce[$scope] as $r) {
                    $cells = array_map(fn ($c) => $r['shown'][$c] ?? $amount($r['cells'][$c] ?? null), $cols);
                    $out[] = ($r['key'] ?? '').' | '.($r['label_ar'] ?? '').' | '.implode(' | ', array_map('json_encode', $cells));
                }
            }
            $out[] = '';
        }
        if ($built['approved_opening']['applied'] ?? false) {
            $out[] = '## NOTE: APPROVED OPENINGS ARE APPLIED. The prior-year column is last year’s approved (issued) statements; the trial balance’s own openings differed from them on the lines marked approved_opening below. The cash flow moves each such line from the trial balance’s own opening (what the bank and the ledgers started from), so a working-capital change in the cash flow may differ from (this year − prior-year column) by about that line’s approved_opening: that is by design, not an error (at most info, once).';
            $out[] = '';
        }
        $out[] = '## TRIAL BALANCE: total of the accounts classified on each line (closing balances, before adjusting entries; approved_opening = the part moved to agree last year\'s approved closing)';
        foreach ($built['line_totals'] ?? [] as $line => $t) {
            $out[] = "{$line} | ".json_encode((int) round($t['amount'])).' | accounts: '.$t['accounts'].(isset($t['approved_opening']) ? ' | approved_opening: '.json_encode((int) round($t['approved_opening'])) : '');
        }
        $out[] = '';
        $out[] = '## THE SYSTEM\'S OWN CHECKS (already shown to the accountant; do not repeat them, only add what they miss)';
        foreach ($built['checks'] ?? [] as $c) {
            if (in_array($c['severity'] ?? null, ['error', 'warning'], true)) {
                $out[] = "- [{$c['severity']}] ".trim((string) ($c['message_ar'] ?? $c['title_ar'] ?? $c['code'] ?? ''));
            }
        }
        $text = implode("\n", $out);

        return ['text' => $text, 'fingerprint' => hash('sha256', $text)];
    }

    /**
     * @return array{verdict: string, summary_ar: string, findings: list<array>, fingerprint: string, at: string, provider: string, model: ?string, usage: ?array}
     */
    public function run(array $built): array
    {
        $brief = self::brief($built);
        $answer = $this->driver->classify(new ToolCall([['text' => self::RULES]], self::TOOL, $brief['text'], 32000))->wait();
        if ($answer->input === []) {
            throw new RuntimeException('The AI gave no answer'.($answer->noToolCall ? " ({$answer->noToolCall})" : ''));
        }

        return self::normalise($answer->input) + ['fingerprint' => $brief['fingerprint'], 'at' => now()->toIso8601String(),
            'provider' => Provider::name(), 'model' => Provider::model(), 'usage' => $answer->usage];
    }

    /** The answer kept to what the page shows: known statements and severities, texts trimmed. */
    public static function normalise(array $input): array
    {
        $findings = [];
        foreach ((array) ($input['findings'] ?? []) as $f) {
            if (! is_array($f) || trim((string) ($f['title_ar'] ?? '')) === '') {
                continue;
            }
            $findings[] = [
                'statement'  => in_array($f['statement'] ?? null, self::STATEMENTS, true) ? $f['statement'] : 'cross',
                'severity'   => in_array($f['severity'] ?? null, ['error', 'warning', 'info'], true) ? $f['severity'] : 'warning',
                'title_ar'   => mb_substr(trim((string) $f['title_ar']), 0, 300),
                'detail_ar'  => mb_substr(trim((string) ($f['detail_ar'] ?? '')), 0, 2000),
                'lines'      => array_values(array_filter(array_map('strval', (array) ($f['lines'] ?? [])), fn ($l) => preg_match('/^[a-z_]+\.[a-z0-9_.]+$/', $l) === 1)),
                'difference' => is_numeric($f['difference'] ?? null) ? round((float) $f['difference'], 2) : null,
            ];
        }
        $order = ['error' => 0, 'warning' => 1, 'info' => 2];
        usort($findings, fn ($a, $b) => $order[$a['severity']] <=> $order[$b['severity']]);
        $verdict = array_filter($findings, fn ($f) => $f['severity'] !== 'info') === [] ? 'ok' : 'issues';

        return ['verdict' => $verdict, 'summary_ar' => mb_substr(trim((string) ($input['summary_ar'] ?? '')), 0, 2000), 'findings' => $findings];
    }

    private const TOOL = [
        'name' => 'submit_review', 'description' => 'The review of the financial statements: what does not tie, if anything.', 'strict' => true,
        'schema' => ['type' => 'object', 'required' => ['summary_ar', 'findings'], 'additionalProperties' => false, 'properties' => [
            'summary_ar' => ['type' => 'string', 'description' => 'Two or three sentences in formal Arabic: the overall result of the review.'],
            'findings'   => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false,
                'required' => ['statement', 'severity', 'title_ar', 'detail_ar', 'lines', 'difference'], 'properties' => [
                    'statement'  => ['type' => 'string', 'enum' => self::STATEMENTS],
                    'severity'   => ['type' => 'string', 'enum' => ['error', 'warning', 'info']],
                    'title_ar'   => ['type' => 'string', 'description' => 'One line in formal Arabic.'],
                    'detail_ar'  => ['type' => 'string', 'description' => 'The figures compared and the computation, in formal Arabic.'],
                    'lines'      => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'The keys of the lines concerned (sofp.cash, is.net_profit, cf.net_change …).'],
                    'difference' => ['type' => ['number', 'null'], 'description' => 'The amount that does not tie, null when none applies.'],
                ]]],
        ]],
    ];

    private const RULES = <<<'TXT'
        You are a senior Saudi chartered accountant reviewing a company's financial statements (IFRS for SMEs as endorsed in
        Saudi Arabia) before they are issued. The statements were built by software:
        - the statement of financial position and the statement of comprehensive income from the trial balance (each line is
          the total of the accounts classified on it, after the adjusting entries);
        - the statement of changes in equity from those two (opening equity = last year's closing; the year's profit; transfers;
          dividends; closing equity = the balance sheet's equity);
        - the statement of cash flows (indirect method) from the other three and the trial balance.
        Check the arithmetic and the links, as a reviewer, and report only what you find wrong or doubtful:
        1. Every total equals the sum of its lines (both years). Total assets = total liabilities + total equity (both years).
        2. Profit for the year in the income statement = the profit in the changes in equity = the start of the cash flow
           (profit before zakat there, with zakat paid shown separately); total comprehensive income consistent.
        3. Changes in equity: each column's closing = opening + movements; closing columns = the balance sheet's equity lines
           (capital, statutory reserve, retained earnings, total) both years; this year's opening = last year's closing.
        4. Cash flows: operating + investing + financing = net change in cash; opening cash = last year's cash in the balance
           sheet; closing cash = this year's cash in the balance sheet (less a bank overdraft if it is counted in cash).
           Non-cash items agree with the income statement (depreciation, end-of-service charge, finance cost, gains on
           disposal). Working-capital changes agree with the balance sheet's movements of those lines (sign: an increase in
           an asset is an outflow, an increase in a liability an inflow).
        5. The statements' lines against the trial balance totals given: a difference not explained by the approved opening
           or the adjusting entries is worth a warning.
        6. Anything else implausible for a Saudi company: a negative balance where there should be none (cash, inventory,
           a provision), zakat out of proportion with the profit, the statutory reserve, a sign that looks reversed.
        Rules: amounts are whole riyals; differences of up to 5 riyals are rounding and are not findings (at most info). Never invent
        figures: use only those given; if a figure is "missing" say so once. Do not repeat what the system's own checks
        already say. Severity: error = does not tie / a statement is wrong; warning = doubtful, to check; info = a remark.
        Write title_ar, detail_ar and summary_ar in formal Arabic (Modern Standard Arabic), using «القوائم المالية»,
        «قائمة المركز المالي», «قائمة الدخل الشامل», «قائمة التغيرات في حقوق الملكية», «قائمة التدفقات النقدية»,
        «ميزان المراجعة». Give the figures you compared in detail_ar. If everything ties, return no findings and say so in
        summary_ar.
        TXT;
}
