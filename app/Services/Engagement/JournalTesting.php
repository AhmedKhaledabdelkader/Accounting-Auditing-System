<?php

namespace App\Services\Engagement;

use App\Models\AuditPlan;
use App\Models\Company;
use App\Models\MaterialityVersion;
use App\Models\Misstatement;
use App\Models\User;
use App\Services\AmountParser;
use App\Services\Audit\Materiality;
use App\Services\Audit\SalesListReader;
use App\Services\Portal\Workspace;
use App\Support\ImportNormalizer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Testing the journal entries (ISA 240.32(a), 2026-12-08: «اختبار قيود اليومية»).
 *
 * The population: the client's journal (Excel or CSV: its header found by its words, config/journals.php), or, when the
 * accountant already uploaded the accounts' statements for the samples (a file of several accounts), those statements
 * (their voucher numbers put the entries back together; nothing asked twice). Its completeness against the trial balance:
 * the journal's debits against the trial balance's movements of the year, and how many of its accounts with a movement the
 * journal names.
 *
 * The selection: every entry scored on the characteristics of fraud (ISA 240.A44): posted after the period or in its last
 * days, on a weekend, a round amount, at or above the performance materiality, words of adjustment or reversal, no
 * description, a user who seldom posts, an account seldom used, marked manual. The accountant adds or takes off entries;
 * each chosen entry gets its result (as expected, or an exception: a misstatement of the year, ISA 450, kept in step).
 *
 * The entries read are kept in a file of their own (the plan keeps the summary, the chosen entries and their results:
 * the engagement's status reads the plan on every request).
 */
final class JournalTesting
{
    /** The lines of a chosen entry kept on the plan (the entries' file keeps them all). */
    private const SHOWN_LINES = 40;

    /** The paper as the page shows it. */
    public function state(Company $company, int $year): array
    {
        $plan = AuditPlan::of($company, $year);
        $j = (array) ($plan->journals ?? []);
        $version = MaterialityVersion::current($company, $year);
        $statements = $this->statementsSource($plan);
        $selected = [];
        foreach ((array) ($j['selected'] ?? []) as $key => $e) {
            $selected[] = $e + ['key' => (int) $key, 'result' => $j['results'][$key] ?? null];
        }
        usort($selected, fn ($a, $b) => [$b['score'], $a['key']] <=> [$a['score'], $b['key']]);

        return [
            'year' => $year,
            'source' => isset($j['source']) ? ['kind' => $j['source'], 'name' => $j['name'] ?? null, 'read_at' => $j['read_at'] ?? null,
                'lines' => $j['lines'] ?? 0, 'entries' => $j['entries_count'] ?? 0, 'truncated' => (bool) ($j['truncated'] ?? false),
                'users' => $j['users'] ?? [], 'period' => $j['period'] ?? null] : null,
            // The accounts' statements of the samples, when they can serve (not read again).
            'statements_available' => $statements !== null ? ['name' => $statements['name'] ?? null, 'accounts' => count((array) ($statements['accounts'] ?? []))] : null,
            'completeness' => $j['completeness'] ?? null,
            'criteria' => array_map(fn ($c) => ['key' => $c, 'count' => (int) ($j['criteria_counts'][$c] ?? 0)], (array) config('journals.criteria')),
            'performance' => $version?->performance,
            'selected' => $selected,
            'conclusion' => (string) ($j['conclusion'] ?? ''),
            'suggested_conclusion' => self::conclusionSuggestion($selected),
            'exceptions' => count(array_filter($selected, fn ($e) => ($e['result']['result'] ?? null) === 'exception')),
            'status' => self::done($j),
        ];
    }

    /** The accounts' statements read for the samples (several accounts, with debits and credits and voucher numbers), or null. */
    private function statementsSource(AuditPlan $plan): ?array
    {
        $s = (array) ($plan->sales ?? []);
        if (count((array) ($s['accounts'] ?? [])) < 2 || ($s['kind'] ?? null) !== 'statement') {
            return null;
        }
        $numbered = array_filter(array_slice((array) ($s['rows'] ?? []), 0, 200), fn ($r) => ($r['number'] ?? null) !== null);

        return $numbered === [] ? null : $s;
    }

    /** Reads an uploaded journal: its lines (date, number, account, description, debit, credit, user, type). */
    public static function readFile(string $path): array
    {
        $book = \App\Support\SpreadsheetFile::load($path);
        $best = null;
        foreach ($book->getAllSheets() as $sheet) {
            $read = self::grid($sheet->toArray(null, true, false, false));
            if ($read !== null && ($best === null || count($read['lines']) > count($best['lines']))) {
                $best = $read;
            }
        }
        if ($best === null) {
            throw new RuntimeException('no_header');
        }

        return $best;
    }

    /** A sheet read as a journal, or null when no row reads as its header (an amount column and two others). */
    public static function grid(array $grid): ?array
    {
        $patterns = (array) config('journals.columns');
        $headerAt = null;
        $map = [];
        foreach (array_slice($grid, 0, 40, true) as $r => $cells) {
            $found = [];
            foreach ($cells as $c => $v) {
                $text = trim((string) $v);
                if ($text === '' || is_numeric($text) || mb_strlen($text) > 60) {
                    continue;
                }
                // The account's name before its number (both say «الحساب»).
                foreach (['account_name' => $patterns['account_name']] + $patterns as $key => $pattern) {
                    if (! isset($found[$key]) && ! in_array($c, $found, true) && preg_match($pattern, $text) === 1) {
                        $found[$key] = $c;
                        break;
                    }
                }
            }
            if (isset($found['debit'], $found['credit']) && count($found) >= 3 && count($found) > count($map)) {
                [$headerAt, $map] = [$r, $found];
            }
        }
        if ($headerAt === null) {
            return null;
        }
        $lines = [];
        $max = (int) config('journals.max_lines', 60000);
        $truncated = false;
        $last = ['date' => null, 'number' => null, 'user' => null, 'type' => null];
        foreach (array_slice($grid, $headerAt + 1, null, true) as $cells) {
            $texts = implode(' ', array_filter(array_map(fn ($v) => trim((string) $v), $cells), fn ($t) => $t !== '' && ! is_numeric($t)));
            if (preg_match('/^(الإجمالي|الاجمالي|إجمالي|اجمالي|المجموع|total)/iu', trim($texts)) === 1) {
                continue;
            }
            $debit = round(abs((float) (AmountParser::parse($cells[$map['debit']] ?? null) ?? 0)), 2);
            $credit = round(abs((float) (AmountParser::parse($cells[$map['credit']] ?? null) ?? 0)), 2);
            if ($debit < 0.005 && $credit < 0.005) {
                continue;
            }
            // A journal printed entry by entry: the date, the number and the user on the entry's first line only.
            $line = [];
            foreach (['date', 'number', 'user', 'type'] as $k) {
                $v = isset($map[$k]) ? ($k === 'date' ? SalesListReader::date($cells[$map[$k]] ?? null) : SalesListReader::text($cells[$map[$k]] ?? null)) : null;
                $line[$k] = $v ?? $last[$k];
                $last[$k] = $line[$k];
            }
            $lines[] = $line + [
                'account' => isset($map['account']) ? SalesListReader::text(AmountParser::asciiDigits((string) ($cells[$map['account']] ?? ''))) : null,
                'account_name' => isset($map['account_name']) ? SalesListReader::text($cells[$map['account_name']] ?? null) : null,
                'description' => isset($map['description']) ? SalesListReader::text($cells[$map['description']] ?? null) : null,
                'debit' => $debit, 'credit' => $credit];
            if (count($lines) >= $max) {
                $truncated = true;
                break;
            }
        }

        return ['lines' => $lines, 'truncated' => $truncated, 'columns' => array_keys($map)];
    }

    /** The accounts' statements of the samples as journal lines (each statement's line a line of its voucher). */
    public static function linesFromStatements(array $sales): array
    {
        $names = [];
        foreach ((array) ($sales['accounts'] ?? []) as $a) {
            $names[$a['number']] = $a['name'];
        }
        $lines = [];
        foreach ((array) ($sales['rows'] ?? []) as $r) {
            $debit = (float) ($r['debit'] ?? 0);
            $credit = (float) ($r['credit'] ?? 0);
            if ($debit < 0.005 && $credit < 0.005) {
                continue;
            }
            $lines[] = ['date' => $r['date'] ?? null, 'number' => $r['number'] ?? null, 'user' => null, 'type' => null,
                'account' => $r['account'] ?? null, 'account_name' => $names[$r['account'] ?? ''] ?? null, 'description' => $r['party'] ?? null,
                'debit' => round($debit, 2), 'credit' => round($credit, 2)];
        }

        return $lines;
    }

    /**
     * Reads the population (the file's lines, or the statements'), puts the entries together, tests the completeness, scores
     * and chooses the entries, and saves it (the results of the entries chosen before are kept where the entry is still there).
     */
    public function load(Company $company, int $year, array $lines, string $source, ?string $name, ?string $file, bool $truncated, User $user): array
    {
        if ($lines === []) {
            throw new RuntimeException('empty');
        }
        $entries = self::entries($lines);
        $plan = AuditPlan::of($company, $year);
        $before = (array) ($plan->journals ?? []);
        $period = Workspace::periodOf($company, $year);
        $periodStart = CarbonImmutable::instance($period['start']);
        $periodEnd = CarbonImmutable::instance($period['end']);
        $version = MaterialityVersion::current($company, $year);
        [$scored, $counts] = self::score($entries, $periodEnd, $version?->performance);
        $selected = self::choose($scored);

        $path = "journals/{$company->id}/{$year}-".Str::uuid().'.json';
        Storage::disk('local')->put($path, json_encode($entries, JSON_UNESCAPED_UNICODE));
        if (! empty($before['entries_file']) && $before['entries_file'] !== $path) {
            Storage::disk('local')->delete($before['entries_file']);
        }
        $users = array_count_values(array_filter(array_column($entries, 'user')));
        arsort($users);
        $in = array_filter($entries, fn ($e) => $e['date'] === null || ($e['date'] >= $periodStart->toDateString() && $e['date'] <= $periodEnd->toDateString()));

        // The results already recorded stay with their entry (the same number and total).
        $results = [];
        $oldByNumber = [];
        foreach ((array) ($before['selected'] ?? []) as $k => $e) {
            if (isset($before['results'][$k])) {
                $oldByNumber[($e['number'] ?? '').'|'.$e['total']] = $before['results'][$k];
            }
        }
        foreach ($selected as $k => $e) {
            if (isset($oldByNumber[($e['number'] ?? '').'|'.$e['total']])) {
                $results[$k] = $oldByNumber[($e['number'] ?? '').'|'.$e['total']];
            }
        }

        $plan->journals = [
            'source' => $source, 'name' => $name, 'file' => $file, 'entries_file' => $path, 'read_at' => now()->toIso8601String(), 'read_by' => $user->name,
            'lines' => count($lines), 'entries_count' => count($entries), 'truncated' => $truncated, 'all_lines' => true,
            'users' => array_slice(array_map(fn ($u, $n) => ['name' => $u, 'entries' => $n], array_keys($users), $users), 0, 20),
            'period' => ['in' => count($in), 'outside' => count($entries) - count($in)],
            'completeness' => $this->completeness($company, $year, $entries),
            'criteria_counts' => $counts,
            'selected' => $selected,
            'results' => $results,
            'conclusion' => $before['conclusion'] ?? null,
        ];
        $plan->updated_by = $user->id;
        $plan->save();
        $this->syncMisstatements($company, $year, $plan->journals, $user);
        \App\Models\AuditLog::record($company, $year, 'read', 'journals', $plan->id, null, ['source' => $source, 'entries' => count($entries), 'selected' => count($selected)]);

        return $plan->journals;
    }

    /**
     * The lines put together as entries: by their voucher number (with the date: a number reused another day is another
     * entry); a line without a number its own entry. Each: its key (1…), number, date, user, type, descriptions, lines, total.
     */
    public static function entries(array $lines): array
    {
        $groups = [];
        foreach ($lines as $i => $l) {
            $id = $l['number'] !== null ? $l['number'].'|'.($l['date'] ?? '') : '#'.$i;
            $groups[$id][] = $l;
        }
        $out = [];
        $k = 0;
        foreach ($groups as $ls) {
            $k++;
            $descriptions = array_values(array_unique(array_filter(array_column($ls, 'description'))));
            $out[] = ['key' => $k, 'number' => $ls[0]['number'], 'date' => $ls[0]['date'], 'user' => $ls[0]['user'], 'type' => $ls[0]['type'],
                'description' => mb_substr(implode(' / ', $descriptions), 0, 300),
                'debit' => round(array_sum(array_column($ls, 'debit')), 2), 'credit' => round(array_sum(array_column($ls, 'credit')), 2),
                'total' => round(max(array_sum(array_column($ls, 'debit')), array_sum(array_column($ls, 'credit'))), 2),
                'lines' => array_map(fn ($l) => ['account' => $l['account'], 'account_name' => $l['account_name'], 'description' => $l['description'],
                    'debit' => $l['debit'], 'credit' => $l['credit']], $ls)];   // all of them: the completeness and the samples read them
        }

        return $out;
    }

    /**
     * Each entry with the criteria it meets (ISA 240.A44) and its score; the count of entries per criterion.
     *
     * @return array{0: list<array>, 1: array<string, int>}
     */
    public static function score(array $entries, CarbonImmutable $periodEnd, ?float $performance): array
    {
        $c = (array) config('journals');
        $users = array_count_values(array_filter(array_column($entries, 'user')));
        $userCount = count($users);
        $accountUse = [];
        foreach ($entries as $e) {
            foreach (array_unique(array_filter(array_map(fn ($l) => $l['account'] ?? $l['account_name'], $e['lines']))) as $a) {
                $accountUse[$a] = ($accountUse[$a] ?? 0) + 1;
            }
        }
        $lastDays = $periodEnd->subDays((int) $c['period_end_days'] - 1)->toDateString();
        $end = $periodEnd->toDateString();
        $counts = array_fill_keys((array) $c['criteria'], 0);
        $out = [];
        foreach ($entries as $e) {
            $why = [];
            $date = $e['date'] !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $e['date']) ? $e['date'] : null;
            if ($date !== null && $date > $end) {
                $why[] = 'after_period';
            } elseif ($date !== null && $date >= $lastDays) {
                $why[] = 'period_end';
            }
            if ($date !== null && in_array((int) CarbonImmutable::parse($date)->format('N'), (array) $c['weekend_days'], true)) {
                $why[] = 'weekend';
            }
            if ($e['total'] >= (float) $c['round_minimum'] && fmod($e['total'], (float) $c['round_unit']) < 0.005) {
                $why[] = 'round';
            }
            if ($performance !== null && $performance > 0 && $e['total'] >= $performance) {
                $why[] = 'large';
            }
            if ($e['description'] !== '' && preg_match($c['keywords'], $e['description'].' '.($e['type'] ?? '')) === 1) {
                $why[] = 'keywords';
            }
            if (trim($e['description']) === '') {
                $why[] = 'no_description';
            }
            if ($userCount >= 3 && $e['user'] !== null && $users[$e['user']] <= max(1, count($entries) * (float) $c['rare_user_share'])) {
                $why[] = 'rare_user';
            }
            foreach ($e['lines'] as $l) {
                $a = $l['account'] ?? $l['account_name'];
                if ($a !== null && ($accountUse[$a] ?? 0) <= (int) $c['rare_account_entries'] && count($entries) >= 50) {
                    $why[] = 'rare_account';
                    break;
                }
            }
            if ($e['type'] !== null && preg_match('/يدوي|manual|عام|general|jv/iu', $e['type']) === 1) {
                $why[] = 'manual';
            }
            foreach ($why as $w) {
                $counts[$w]++;
            }
            $out[] = $e + ['reasons' => $why, 'score' => count($why)];
        }

        return [$out, $counts];
    }

    /**
     * The entries chosen: every one posted after the period or at or above the performance materiality, then the highest
     * scores (from config journals.select_score), the most config select_max; at least select_min (the highest scores, then the
     * largest) where the journal has them. Keyed by the entry's key, its lines kept.
     */
    public static function choose(array $scored): array
    {
        $c = (array) config('journals');
        usort($scored, fn ($a, $b) => [count(array_intersect($b['reasons'], ['after_period', 'large'])) > 0, $b['score'], $b['total']]
            <=> [count(array_intersect($a['reasons'], ['after_period', 'large'])) > 0, $a['score'], $a['total']]);
        $out = [];
        foreach ($scored as $e) {
            $must = array_intersect($e['reasons'], ['after_period', 'large']) !== [];
            $enough = count($out) >= (int) $c['select_min'];
            if (count($out) >= (int) $c['select_max'] || (! $must && $e['score'] < (int) $c['select_score'] && $enough)) {
                continue;
            }
            if (! $must && $e['score'] === 0 && $enough) {
                continue;
            }
            $out[$e['key']] = ['lines' => array_slice($e['lines'], 0, self::SHOWN_LINES)] + $e + ['manual' => false];
        }

        return $out;
    }

    /** The journal against the trial balance: debits against the year's movements, the accounts with a movement it names. */
    private function completeness(Company $company, int $year, array $entries): ?array
    {
        $run = Materiality::run($company, Materiality::report($company, $year));
        if ($run === null) {
            return null;
        }
        $tbDebit = 0.0;
        $moved = [];
        foreach ((array) ($run->result['data'] ?? []) as $r) {
            if (($r['row_type'] ?? 'account') !== 'account') {
                continue;
            }
            $tbDebit += (float) ($r['period_debit'] ?? 0);
            if (((float) ($r['period_debit'] ?? 0) + (float) ($r['period_credit'] ?? 0)) > 0.005) {
                $moved[] = ['number' => isset($r['account_number']) ? (string) $r['account_number'] : null, 'name' => trim((string) ($r['account_name'] ?? ''))];
            }
        }
        // Each account with a movement looked for by its number, then by its name.
        $byNumber = [];
        $byName = [];
        foreach ($entries as $e) {
            foreach ($e['lines'] as $l) {
                [$number, $name] = self::accountOf($l);
                $number !== '' && $byNumber[$number] = true;
                $name !== '' && $byName[$name] = true;
            }
        }
        $unmatched = array_values(array_filter($moved, function ($a) use ($byNumber, $byName) {
            [$number, $name] = self::accountOf(['account' => $a['number'], 'account_name' => $a['name']]);

            return ! ($number !== '' && isset($byNumber[$number])) && ! ($name !== '' && isset($byName[$name]));
        }));
        $tolerance = (float) config('journals.tolerance_percent', 2);
        $debit = round(array_sum(array_column($entries, 'debit')), 2);
        $credit = round(array_sum(array_column($entries, 'credit')), 2);
        $diff = $tbDebit > 0 ? round(($debit - $tbDebit) * 100 / $tbDebit, 1) : null;

        return ['journal_debit' => $debit, 'journal_credit' => $credit, 'balanced' => abs($debit - $credit) < 1,
            'tb_debit' => round($tbDebit, 2), 'difference_percent' => $diff,
            'tb_accounts_moved' => count($moved), 'tb_accounts_named' => count($moved) - count($unmatched),
            // The accounts with a movement the journal doesn't name (the first 100).
            'unmatched_accounts' => array_slice($unmatched, 0, 100), 'tolerance_percent' => $tolerance,
            // Complete when its debits are within the tolerance (config journals.tolerance_percent) of the trial balance's
            // movements (the statements' kind of journal: each account's statement, so a whole journal) and it is balanced.
            'complete' => $diff !== null && abs($diff) <= $tolerance && abs($debit - $credit) < 1];
    }

    /**
     * An account as compared between the journal and the trial balance: its number (Latin digits, no spaces, no «.0» a
     * spreadsheet adds) and its name normalised. A cell holding both («1101 - الصندوق») gives both.
     *
     * @return array{0: string, 1: string}
     */
    private static function accountOf(array $line): array
    {
        $number = trim(AmountParser::asciiDigits((string) ($line['account'] ?? '')));
        $name = trim((string) ($line['account_name'] ?? ''));
        foreach ([$number, $name] as $cell) {
            if (preg_match('/^(\d[\d.\/]*)\s*[-–—:]\s*(\D.*)$/u', AmountParser::asciiDigits($cell), $m) === 1) {
                [$number, $name] = [$m[1], $m[2]];
                break;
            }
        }
        if ($number !== '' && preg_match('/\d/', $number) !== 1) {   // a name in the account's column
            [$number, $name] = ['', $name !== '' ? $name : $number];
        }

        return [preg_replace(['/\s+/u', '/\.0+$/'], '', $number), ImportNormalizer::text($name)];
    }

    /**
     * The journal read, as an accounts' file the samples can be drawn from (RevenueSampling): its accounts, and each line with
     * its debit and credit. Null without one, or when it was read before all its lines were kept (it is uploaded again then).
     */
    public static function ledger(AuditPlan $plan): ?array
    {
        $j = (array) ($plan->journals ?? []);
        $file = $j['entries_file'] ?? null;
        if (empty($j['all_lines']) || ! empty($j['truncated']) || $file === null || ! Storage::disk('local')->exists($file)) {
            return null;
        }
        $accounts = [];
        $rows = [];
        foreach ((array) json_decode((string) Storage::disk('local')->get($file), true) as $e) {
            foreach ((array) $e['lines'] as $l) {
                $key = (string) ($l['account'] ?? $l['account_name'] ?? '');
                if ($key === '') {
                    continue;
                }
                $accounts[$key] ??= ['number' => $key, 'name' => (string) ($l['account_name'] ?? $key)];
                $rows[] = ['account' => $key, 'date' => $e['date'], 'number' => $e['number'], 'party' => $l['description'] ?? $e['description'],
                    'debit' => (float) $l['debit'], 'credit' => (float) $l['credit'], 'amount' => max((float) $l['debit'], (float) $l['credit']), 'kind' => 'sale'];
            }
        }

        return $rows === [] ? null : ['name' => $j['name'] ?? null, 'accounts' => array_values($accounts), 'rows' => $rows];
    }

    /** One entry of the journal read, by its key (to add it to the ones chosen). */
    public function entry(AuditPlan $plan, int $key): ?array
    {
        $file = $plan->journals['entries_file'] ?? null;
        if ($file === null || ! Storage::disk('local')->exists($file)) {
            return null;
        }
        foreach ((array) json_decode((string) Storage::disk('local')->get($file), true) as $e) {
            if ((int) $e['key'] === $key) {
                return $e;
            }
        }

        return null;
    }

    /** The journal's entries that match a search (number, description, user, amount): the most 50. */
    public function search(AuditPlan $plan, string $q): array
    {
        $file = $plan->journals['entries_file'] ?? null;
        if ($file === null || ! Storage::disk('local')->exists($file) || trim($q) === '') {
            return [];
        }
        $q = mb_strtolower(AmountParser::asciiDigits(trim($q)));
        $out = [];
        foreach ((array) json_decode((string) Storage::disk('local')->get($file), true) as $e) {
            $hay = mb_strtolower(implode(' ', [$e['number'] ?? '', $e['description'] ?? '', $e['user'] ?? '', $e['date'] ?? '', (string) $e['total']]));
            if (str_contains($hay, $q)) {
                $out[] = array_diff_key($e, ['lines' => 1]);
                if (count($out) >= 50) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Saves the choice and the results: entries taken off (not with a result), entries added (read from the journal), each
     * chosen entry's result, the conclusion. An exception with an amount is a misstatement of the year.
     */
    public function save(Company $company, int $year, array $d, User $user): void
    {
        $plan = AuditPlan::of($company, $year);
        $j = (array) ($plan->journals ?? []);
        foreach ((array) ($d['remove'] ?? []) as $k) {
            unset($j['selected'][$k], $j['results'][$k]);
        }
        foreach ((array) ($d['add'] ?? []) as $k) {
            if (! isset($j['selected'][$k]) && ($e = $this->entry($plan, (int) $k)) !== null) {
                $j['selected'][$k] = ['lines' => array_slice($e['lines'], 0, self::SHOWN_LINES)] + $e + ['reasons' => [], 'score' => 0, 'manual' => true];
            }
        }
        foreach ((array) ($d['results'] ?? []) as $k => $r) {
            if (! isset($j['selected'][$k])) {
                continue;
            }
            if (($r['result'] ?? null) === null) {
                unset($j['results'][$k]);

                continue;
            }
            $j['results'][$k] = array_filter(['result' => $r['result'], 'note' => trim((string) ($r['note'] ?? '')),
                'evidence' => trim((string) ($r['evidence'] ?? '')),
                'amount' => $r['result'] === 'exception' && isset($r['amount']) ? round(abs((float) $r['amount']), 2) : null,
                'effect' => $r['result'] === 'exception' ? ($r['effect'] ?? 'pl') : null,
                'by' => $user->name, 'at' => now()->toDateTimeString()], fn ($v) => $v !== null && $v !== '');
        }
        if (array_key_exists('conclusion', $d)) {
            $j['conclusion'] = trim((string) $d['conclusion']) ?: null;
        }
        $before = $plan->journals;
        $plan->journals = $j;
        $plan->updated_by = $user->id;
        $plan->save();
        $this->syncMisstatements($company, $year, $j, $user);
        \App\Models\AuditLog::record($company, $year, 'update', 'journals', $plan->id,
            ['selected' => count((array) ($before['selected'] ?? [])), 'results' => count((array) ($before['results'] ?? []))],
            ['selected' => count((array) ($j['selected'] ?? [])), 'results' => count((array) ($j['results'] ?? [])), 'conclusion' => $j['conclusion'] ?? null]);
    }

    /** The exceptions with an amount as misstatements of the year (source journal, the entry's key): added, changed, removed. */
    private function syncMisstatements(Company $company, int $year, array $j, User $user): void
    {
        $want = [];
        foreach ((array) ($j['results'] ?? []) as $k => $r) {
            if (($r['result'] ?? null) === 'exception' && ($r['amount'] ?? 0) > 0 && isset($j['selected'][$k])) {
                $e = $j['selected'][$k];
                $amount = (float) $r['amount'];
                $want[(int) $k] = ['kind' => 'factual', 'amount' => $amount,
                    'description' => mb_substr('اختبار قيود اليومية: القيد '.($e['number'] ?? $k).($e['date'] ? ' بتاريخ '.$e['date'] : '').' - '.($r['note'] ?? ''), 0, 1000),
                    'effect_pl' => ($r['effect'] ?? 'pl') === 'pl' ? -$amount : 0.0, 'effect_assets' => ($r['effect'] ?? 'pl') === 'bs' ? -$amount : 0.0];
            }
        }
        $existing = Misstatement::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('source', 'journal')->get()->keyBy('source_id');
        foreach ($existing as $id => $m) {
            if (! isset($want[$id])) {
                $m->delete();
            }
        }
        foreach ($want as $k => $data) {
            $m = $existing[$k] ?? new Misstatement(['office_id' => $company->office_id, 'company_id' => $company->id, 'year' => $year, 'source' => 'journal',
                'source_id' => $k, 'created_by' => $user->id]);
            $m->fill($data);
            $m->save();
        }
    }

    private static function conclusionSuggestion(array $selected): string
    {
        if ($selected === []) {
            return '';
        }
        $tested = array_filter($selected, fn ($e) => isset($e['result']['result']));
        $ex = array_filter($tested, fn ($e) => $e['result']['result'] === 'exception');
        if (count($tested) < count($selected)) {
            return '';
        }

        return $ex === []
            ? 'تم فحص '.count($selected).' قيدًا اختيرت وفق خصائص مخاطر الغش (القيود بعد نهاية الفترة وفي آخرها، المبالغ المقربة، القيود الكبيرة، قيود التسوية والعكس، المستخدمين والحسابات غير المعتادة)، وتبين أنها مؤيدة بمستندات مناسبة ومعتمدة ولها مبرر تجاري، ولم تظهر مؤشرات على تجاوز الإدارة لأدوات الرقابة.'
            : 'تم فحص '.count($selected).' قيدًا اختيرت وفق خصائص مخاطر الغش، وظهرت '.count($ex).' استثناءات سُجلت ضمن سجل التحريفات، وتم تقييم أثرها وما إذا كانت تشير إلى غش أو تجاوز للرقابة، ومراعاة ذلك في تقييم المخاطر والرأي.';
    }

    /**
     * What the test still needs (cheap, from the plan only): the journal read, entries chosen, each with its result, an
     * exception with its amount or its note, the conclusion.
     *
     * @return array{started: bool, complete: bool, missing: list<string>, untested: int, exceptions: int}
     */
    public static function done(array $j): array
    {
        $missing = [];
        if (empty($j['source'])) {
            $missing[] = 'journal';
        }
        $selected = (array) ($j['selected'] ?? []);
        if (! empty($j['source']) && $selected === []) {
            $missing[] = 'selection';
        }
        $untested = 0;
        $exceptions = 0;
        foreach ($selected as $k => $e) {
            $r = $j['results'][$k] ?? null;
            if ($r === null) {
                $untested++;
            } elseif ($r['result'] === 'exception') {
                $exceptions++;
                if (empty($r['note'])) {
                    $missing[] = 'exception_note';
                }
            }
        }
        if ($untested > 0) {
            $missing[] = 'results';
        }
        if (trim((string) ($j['conclusion'] ?? '')) === '') {
            $missing[] = 'conclusion';
        }

        return ['started' => ! empty($j['source']), 'complete' => array_unique($missing) === [], 'missing' => array_values(array_unique($missing)),
            'untested' => $untested, 'exceptions' => $exceptions];
    }

    public static function saveRules(): array
    {
        return [
            'year' => ['required', 'integer', 'between:2000,2100'],
            'remove' => ['nullable', 'array', 'max:500'],
            'remove.*' => ['integer', 'min:1'],
            'add' => ['nullable', 'array', 'max:100'],
            'add.*' => ['integer', 'min:1'],
            'results' => ['nullable', 'array', 'max:500'],
            'results.*' => ['array'],
            'results.*.result' => ['nullable', 'in:ok,exception'],
            'results.*.note' => ['nullable', 'string', 'max:2000'],
            'results.*.evidence' => ['nullable', 'string', 'max:1000'],
            'results.*.amount' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'results.*.effect' => ['nullable', 'in:pl,bs'],
            'conclusion' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** The statements of the samples, when they can serve as the journal. */
    public function statements(AuditPlan $plan): ?array
    {
        return $this->statementsSource($plan);
    }
}
