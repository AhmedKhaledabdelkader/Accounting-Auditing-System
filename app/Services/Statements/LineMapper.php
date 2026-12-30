<?php

namespace App\Services\Statements;

use App\Services\ParentRows;
use InvalidArgumentException;

/**
 * Maps each classified account row to statement lines (plan §4.2 step 2). Priority: per-report override → side rule →
 * sub-class rule → main-class rule; an expense by nature takes its line from its function: the file's own label first,
 * then the config default (Q34). Each column group gets its own line, so a bank overdrawn last year and in funds now is
 * an overdraft in the comparative and cash this year. Lines are {line => share}: an override may split an account.
 *
 * Nothing is re-mapped silently: when a check doubts a row (pending_flags, a periodic-inventory pair), the row keeps its
 * line and becomes pending, with the reason and any proposal. The classifier's labels and the client's own column are
 * defaults, never trusted over a check.
 */
final class LineMapper
{
    private const MATERIALITY_KEY = 'classification.materiality_threshold';

    public function __construct(private LineCatalogue $catalogue, private PeriodicInventoryPairs $pairs)
    {
    }

    /**
     * @param list<array> $rows      the run's rows (result.data)
     * @param array       $options   overrides: [row => line | [line => share]], excluded: [row => the user's reason],
     *                               tags: [row => [tag]], partners_current: liability | equity
     * @return array{rows: array<int, array>, unmapped: array<int, array>, excluded: array<int, array>, proposals: list<array>, parent_proposals: list<array>}
     */
    public function map(array $rows, LayoutProfile $profile, array $options = []): array
    {
        $overrides = $options['overrides'] ?? [];
        $excluded  = $options['excluded'] ?? [];
        $tags      = $options['tags'] ?? [];
        $result    = ['rows' => [], 'unmapped' => [], 'excluded' => [], 'proposals' => [], 'parent_proposals' => []];

        foreach ($rows as $row) {
            $n = $row['row'];
            $ruled = $this->byRule($row, $profile, $options);
            // Q36: deferred finance cost is netted against the loans; it sits against the line's side by nature.
            $contra = in_array('deferred_finance_cost', $tags[$n] ?? [], true) ? ['contra' => true] : [];

            // The user's line or tag wins; what the rule alone gives is kept as `original` (the review shows both, PR 13c).
            $original = ['original' => isset($ruled['rows'])
                ? ['lines' => $ruled['rows']['lines']['closing'], 'reason' => null]
                : ['lines' => null, 'reason' => ($ruled['unmapped'] ?? $ruled['excluded'])['reason']]];
            if (isset($excluded[$n])) {
                // Left out of the statements by the user, with a reason (an override): its balance is counted elsewhere.
                $result['excluded'][$n] = ['row' => $n, 'reason' => 'user', 'note' => $excluded[$n]] + $original;
                continue;
            }
            if (isset($overrides[$n])) {
                $lines = $this->shares($overrides[$n]);
                $result['rows'][$n] = $this->mapping($n, ['closing' => $lines, 'opening' => $lines], 'override', 'ok', [], $contra + $original);
                continue;
            }
            if ($contra !== []) {
                $lines = [$this->catalogue->tags()['deferred_finance_cost'] => 1.0];
                $result['rows'][$n] = $this->mapping($n, ['closing' => $lines, 'opening' => $lines], 'tag', 'ok', [], $contra + $original);
                continue;
            }
            $result[array_key_first($ruled)][$n] = reset($ruled);

            // A probable parent (its balances are the rows' below it): counted where the rule puts it, pending, and
            // proposed for exclusion until the user excludes it or keeps it (an override).
            $flag = collect($row['data_flags'] ?? [])->firstWhere('type', ParentRows::AMOUNTS);
            if ($flag !== null && isset($result['rows'][$n])) {
                $result['rows'][$n]['status'] = 'pending_confirmation';
                $result['rows'][$n]['reasons'][] = ['code' => ParentRows::AMOUNTS, 'message' => $flag['message']];
                $result['parent_proposals'][] = ['row' => $n, 'rows' => $flag['rows'] ?? [], 'current_line' => (string) array_key_first($result['rows'][$n]['lines']['closing']),
                    'message' => $flag['message'], 'message_phrase' => $flag['message_phrase'] ?? null];
            }
        }

        $this->bySiblings($rows, $result['rows']);
        $this->capContras($rows, $result['rows'], $profile, (array) ($options['analysed'] ?? []) + (array) ($options['contra_amounts'] ?? []));

        // Periodic-inventory safety net (Q32b): proposals only; the rows stay where they are, pending.
        foreach ($this->pairs->find($rows, $result['rows'], $profile) as $proposal) {
            $result['proposals'][] = $proposal;
            $n = $proposal['row'];
            if (($result['rows'][$n]['source'] ?? null) !== 'override') {
                $result['rows'][$n]['status']    = 'pending_confirmation';
                $result['rows'][$n]['reasons'][] = ['code' => 'periodic_inventory_pair', 'message' => $proposal['message']];
            }
        }

        return $result;
    }

    /**
     * 2026-12-13 (تقرير الفحص #2، الجزيرة): an expense placed only by its class's default function (general and
     * administrative, or other) follows the function of its siblings in the client's own chart of accounts: the accounts
     * under the same parent number (40207001 «رواتب واجور المصنع» under 40207, beside «مصاريف احبار وسولفنت», a cost by
     * its class). Only when at least two siblings are placed for sure (by their class, the client's own column, or a
     * default of cost or selling) and all agree; the row says why, and the user can move it back.
     *
     * @param list<array> $rows
     * @param array<int, array> $mapped LineMapper rows, changed in place
     */
    private function bySiblings(array $rows, array &$mapped): void
    {
        $functions = array_flip(array_filter([
            'cost' => $this->safeFunctionLine('cost'), 'selling' => $this->safeFunctionLine('selling'), 'general_admin' => $this->safeFunctionLine('general_admin'),
        ]));
        $parent = function (array $row): ?string {
            $code = preg_replace('/\D/', '', (string) ($row['account_number'] ?? ''));

            return strlen($code) >= 7 ? substr($code, 0, strlen($code) - 3) : null;
        };
        $byRow = array_column($rows, null, 'row');
        $sure = [];
        foreach ($mapped as $n => $m) {
            $line = array_key_first($m['lines']['closing'] ?? []);
            $p = isset($byRow[$n]) ? $parent($byRow[$n]) : null;
            if ($p === null || ! isset($functions[$line]) || count($m['lines']['closing']) !== 1) {
                continue;
            }
            $strong = in_array($m['source'], ['main_class', 'function_client', 'override'], true)
                || ($m['source'] === 'function_default' && in_array($m['default_function'] ?? null, ['cost', 'selling'], true));
            if ($strong) {
                $sure[$p][] = $line;
            }
        }
        foreach ($mapped as $n => $m) {
            if ($m['source'] !== 'function_default' || ! in_array($m['default_function'] ?? null, ['general_admin', 'other'], true) || ! isset($byRow[$n])) {
                continue;
            }
            $p = $parent($byRow[$n]);
            $lines = $p !== null ? array_values(array_unique($sure[$p] ?? [])) : [];
            if ($p === null || count($sure[$p] ?? []) < 2 || count($lines) !== 1 || isset($m['lines']['closing'][$lines[0]])) {
                continue;
            }
            $line = $lines[0];
            $mapped[$n]['lines'] = ['closing' => [$line => 1.0], 'opening' => [$line => 1.0]];
            $mapped[$n]['source'] = 'function_sibling';
            $mapped[$n]['function'] = $functions[$line];
            $mapped[$n]['reasons'][] = ['code' => 'function_sibling',
                'message' => "وُضع مع حسابات الفرع {$p} في دليل حسابات العميل (".$this->catalogue->label($line).')؛ وإن كان غير ذلك فانقله.'];
        }
    }

    private function safeFunctionLine(string $function): ?string
    {
        try {
            return $this->catalogue->functionLine($function);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Where the classification alone puts a row, before the user's override or tag.
     *
     * @return array{rows: array}|array{unmapped: array}|array{excluded: array}
     */
    private function byRule(array $row, LayoutProfile $profile, array $options): array
    {
        $n = $row['row'];
        foreach (ParentRows::EXCLUDED as $flag) {
            if ($this->hasFlag($row, $flag)) {
                // Its balance is the sum of accounts already in the file: counting it would double them.
                return ['excluded' => ['row' => $n, 'reason' => $flag]];
            }
        }
        if ($row['sub_class'] === null) {
            return ['unmapped' => ['row' => $n, 'reason' => 'unclassified', 'candidates' => []]];
        }

        $rule = $this->catalogue->rule($row['sub_class'], $row['main_class']);
        if ($rule === null) {
            return ['unmapped' => ['row' => $n, 'reason' => 'no_rule', 'candidates' => []]];
        }
        if (isset($rule['choose'])) {
            // message: Arabic, as always; message_phrase: the same for any language (the state gives it as message_text).
            return ['unmapped' => ['row' => $n, 'reason' => 'choose', 'candidates' => $rule['choose'], 'message' => $rule['reason']]
                + (isset($rule['reason_key']) ? ['message_phrase' => ['key' => 'report_messages.choose_reasons.'.$rule['reason_key'], 'params' => []]] : [])];
        }

        $reasons = [];
        $source  = $rule['source'];
        $extra   = [];
        if (isset($rule['function'])) {
            $client = $this->catalogue->functionOf($row['existing_classification'] ?? null)
                ?? $this->catalogue->functionOf($row['existing_note_classification'] ?? null);
            $function = $client ?? $rule['function'];
            $source   = $client !== null ? 'function_client' : 'function_default';
            $extra    = ['function' => $function, 'default_function' => $rule['function'], 'client_function' => $client];
            $line     = $this->catalogue->functionLine($function);
        } elseif (isset($rule['partners_current'])) {
            $line = $this->catalogue->partnersCurrentLine($options['partners_current'] ?? null);
        } else {
            $line = $rule['line'];
        }
        // 30 ديسمبر 2026 (تذكرة SA-1005): اسم الحساب بيحدد الجزء المتداول من الإيجار والقروض، وأصول حق الاستخدام
        // (ومجمع إهلاكها) مكانها الممتلكات والمعدات بصافيها (قرار المكتب في classification.import) مش «أصول أخرى».
        $byName = self::lineByName($row, $line);
        if ($byName !== null) {
            [$line, $source] = [$byName, 'account_name'];
        }
        if (isset($rule['confirm'])) {
            $reasons[] = ['code' => 'confirm_rule', 'message' => $rule['confirm']];
        }
        foreach ($this->pendingFlags($row) as $flag) {
            $reasons[] = ['code' => $flag['type'], 'message' => $flag['message'] ?? null];
        }

        // Side rules, per column group: the balance decides (a credit bank balance is an overdraft). Then no line nets a debit
        // against a credit (2026-12-20): an account on the other side of its line goes to that side's line (`opposite_lines`).
        // A contra account (an allowance, accumulated depreciation) is never moved: it is deducted on its own line.
        $lines = [];
        $contra = $this->isContra($row);
        foreach (['closing' => $profile->closing($row), 'opening' => $profile->opening($row)] as $group => $net) {
            $side = $net === null || abs($net) <= $this->materiality() ? null : ($net > 0 ? 'debit' : 'credit');
            // A control account whose analysis per party was accepted (PartyBalances) stays on its own line: its parties
            // on the other side leave it by the reclassification entries, never the account as a whole.
            $analysed = $group === 'closing' && array_key_exists($n, (array) ($options['analysed'] ?? []));
            $moved = $side !== null && ! $contra && ! $analysed
                ? ($this->catalogue->sideRule($row['main_class'], $side, $row['sub_class'] ?? null) ?? $this->catalogue->opposite($line, $side)) : null;
            $lines[$group] = [($moved ?? $line) => 1.0];
            if ($moved !== null && $group === 'closing') {
                $source = 'side_rule';
            }
        }

        return ['rows' => $this->mapping($n, $lines, $source, $reasons === [] ? 'ok' : 'pending_confirmation', $reasons, $extra)];
    }

    /**
     * 2026-12-20 (the accountant: «مدين مع المدين و الدائن مع الدائن»): a contra account never takes its line to the other
     * side. An allowance for doubtful debts larger than the customers' balances leaves the receivables at nil and its excess,
     * a credit, on the credit side (`contra_excess_line`): no asset is printed in brackets. The row keeps `contra_excess`
     * (per year) for the check that asks for the adjusting entry. Overrides are the user's and are left alone.
     */
    private function capContras(array $rows, array &$mapped, LayoutProfile $profile, array $analysed = []): void
    {
        $excessLine = $this->catalogue->contraExcessLine();
        if ($excessLine === null) {
            return;
        }
        $byRow = array_column($rows, null, 'row');
        foreach (['closing', 'opening'] as $group) {
            $lines = [];
            foreach ($mapped as $n => $m) {
                $r = $byRow[$n] ?? null;
                $share = $m['lines'][$group] ?? [];
                $net = $r === null ? null : ($group === 'closing' ? $profile->closing($r) : $profile->opening($r));
                // An analysed control account counts as what is left on its line after its parties' reclassification; an
                // allowance the accountant re-measured (input receivables.allowance) as its new amount.
                $net = $group === 'closing' && array_key_exists($n, $analysed) ? (float) $analysed[$n] : $net;
                if ($net === null || count($share) !== 1 || ! str_starts_with($line = (string) array_key_first($share), 'sofp.') || ! $this->catalogue->has($line)) {
                    continue;
                }
                $signed = $net * ($this->catalogue->side($line) === 'debit' ? 1 : -1);
                $contra = ($m['source'] ?? null) !== 'override' && $this->isContra($r) && $signed < 0;
                $lines[$line][$contra ? 'contra' : 'gross'][] = [$n, $signed];
            }
            foreach ($lines as $line => $parts) {
                $contra = array_sum(array_column($parts['contra'] ?? [], 1));
                $total = array_sum(array_column($parts['gross'] ?? [], 1)) + $contra;
                if (($parts['contra'] ?? []) === [] || $total >= -$this->materiality() || $line === $excessLine) {
                    continue;
                }
                $f = min(1.0, -$total / -$contra);   // the part of each contra account beyond the line
                foreach ($parts['contra'] as [$n, $signed]) {
                    $mapped[$n]['lines'][$group] = $f >= 0.999999 ? [$excessLine => 1.0] : [$line => 1 - $f, $excessLine => $f];
                    $mapped[$n]['contra_excess'][$group] = ['line' => $line, 'to' => $excessLine, 'amount' => round(-$signed * $f, 2)];
                }
            }
        }
    }

    private function mapping(int $n, array $lines, string $source, string $status, array $reasons = [], array $extra = []): array
    {
        return ['row' => $n, 'lines' => $lines, 'source' => $source, 'status' => $status, 'reasons' => $reasons] + $extra;
    }

    /** An override: one line, or shares of lines that add up to 1. */
    private function shares(string|array $override): array
    {
        $shares = is_string($override) ? [$override => 1.0] : array_map('floatval', $override);
        foreach (array_keys($shares) as $line) {
            if (! $this->catalogue->has($line)) {
                throw new InvalidArgumentException("Unknown line {$line}");
            }
        }
        if (abs(array_sum($shares) - 1.0) > 0.0001 || min($shares) <= 0) {
            throw new InvalidArgumentException('Shares must be positive and add up to 1');
        }
        return $shares;
    }

    private function pendingFlags(array $row): array
    {
        return array_values(array_filter($row['data_flags'] ?? [], function ($flag) {
            foreach ($this->catalogue->pendingFlags() as $spec) {
                [$type, $severity] = array_pad(explode(':', $spec, 2), 2, null);
                if ($flag['type'] === $type && ($severity === null || ($flag['severity'] ?? null) === $severity)) {
                    return true;
                }
            }
            return false;
        }));
    }

    private function hasFlag(array $row, string $type): bool
    {
        return in_array($type, array_column($row['data_flags'] ?? [], 'type'), true);
    }

    /**
     * A contra account: its class is the other side of most of its main class's (the taxonomy: «مخصص ديون مشكوك في تحصيلها»
     * among the receivables, «مجمع إهلاك» among the fixed assets), or its class or name says an allowance or accumulated
     * depreciation.
     */
    private ?LineAggregator $contras = null;

    /** @var array<string, bool> */
    private array $contraCache = [];

    private function isContra(array $row): bool
    {
        $sub = $row['sub_class'] ?? null;
        try {
            $this->contras ??= new LineAggregator($this->catalogue, app(\App\Repositories\Contracts\TaxonomyRepositoryInterface::class));
            if ($sub !== null && ($this->contraCache[$sub] ??= $this->contras->isContra($sub))) {
                return true;
            }
        } catch (\Throwable) {
            // no taxonomy (a unit test): the words decide
        }

        return self::contraByWords($row);
    }

    /** The current portion of a lease or a loan, or a right-of-use asset, by the account's own name; null: the rule's line stands. */
    public static function lineByName(array $row, ?string $line): ?string
    {
        $name = ($row['account_name'] ?? '').' '.($row['sub_class'] ?? '');
        $current = ['sofp.lease_liabilities_non_current' => 'sofp.lease_liabilities_current', 'sofp.murabaha_loans_non_current' => 'sofp.murabaha_loans_current'];
        if (isset($current[$line])) {
            // The account's own name first (its class may say non-current for the whole lease), then its class.
            foreach ([(string) ($row['account_name'] ?? ''), (string) ($row['sub_class'] ?? '')] as $text) {
                if (preg_match('/غير\s*(ال)?متداول|طويل(ة)?\s*(ال)?(أجل|اجل)|non[\s-]*current|long[\s-]*term/iu', $text) === 1) {
                    return null;
                }
                if (preg_match('/متداول|قصير(ة)?\s*(ال)?(أجل|اجل)|\bcurrent\b|short[\s-]*term/iu', $text) === 1) {
                    return $current[$line];
                }
            }
        }
        if ($line !== 'sofp.ppe' && in_array($line, ['sofp.other_assets', 'sofp.intangible_assets', 'sofp.prepayments_other_receivables'], true)
            && preg_match('/حق\s*(ال)?(إ|ا)?ستخدام|right[\s-]*of[\s-]*use|\bROU\b/iu', $name) === 1) {
            return 'sofp.ppe';
        }

        return null;
    }

    /** A contra account by its class's or its name's words: an allowance, accumulated depreciation (no taxonomy needed). */
    public static function contraByWords(array $row): bool
    {
        return (bool) preg_match('/مخصص\s+(ال)?(ديون|انخفاض|خسائر\s+ائتمان|هبوط|تقادم)|مجمع\s+(ال)?(إهلاك|اهلاك|استهلاك|إطفاء|اطفاء)|allowance|bad\s+debt|doubtful|accumulated\s+(depreciation|amortisation|amortization)/iu',
            ($row['sub_class'] ?? '').' '.($row['account_name'] ?? ''));
    }

    private function materiality(): float
    {
        return (float) config(self::MATERIALITY_KEY, 1.0);
    }
}
