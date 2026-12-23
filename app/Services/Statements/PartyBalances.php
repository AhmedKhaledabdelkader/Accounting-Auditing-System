<?php

namespace App\Services\Statements;

use App\Models\ClientFile;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Models\FinancialReport;
use App\Repositories\Contracts\TaxonomyRepositoryInterface;
use App\Services\Portal\Workspace;
use App\Support\ImportNormalizer;
use Illuminate\Support\Facades\Storage;

/**
 * The customers' and suppliers' balances, party by party (2026-12-21, the accountant: a customers' account in credit, or a
 * suppliers' in debit, nets customers or suppliers of both sides; it is never reclassified as a whole, only per party from
 * the analysis).
 *
 * 1. The control accounts of each kind (config/party_balances.php) in the trial balance, contra accounts left out: their
 *    total and whether it, or one of them, is on the other side of its nature.
 * 2. The analysis: a spreadsheet the client uploaded in the kind's requests (or in the request made for it), read by
 *    PartyLedgerReader; tied to the trial balance (all the control accounts, or one of them) within the rounding limit.
 *    A balance column's side is the one that ties, the kind's nature first.
 * 3. Each party: its side, and whether it is a related party: last year's statements' related-party note, last year's
 *    report's list, this year's list, the articles' partners (each match says where it was found).
 * 4. The reclassification entries per party: a customer in credit to the advances from customers, a supplier in debit to
 *    the advances to suppliers, a related party to due from / due to related parties by its side. Applied to the statements
 *    only once the accountant accepts them, and only while the analysis is the one accepted and ties.
 * 5. An account on its other side with no analysis to read: a request in the client's list asks for it (once).
 *
 * Nothing is assumed: an analysis that doesn't tie is shown with its difference and can't be accepted; a file that can't be
 * read (a PDF) is named, and an Excel copy is asked for.
 */
final class PartyBalances
{
    public function __construct(private TaxonomyRepositoryInterface $taxonomy, private Workspace $workspace)
    {
    }

    /** @return array<string, array> config/party_balances.php kinds */
    public static function kinds(): array
    {
        return (array) config('party_balances.kinds', []);
    }

    private static function tolerance(): float
    {
        return (float) config('party_balances.tolerance', 5.0);
    }

    /**
     * The control accounts of each kind: rows (row => closing, debit − credit), their total, the natural side, and whether
     * the total or a row is on the other side.
     *
     * @return array<string, array{rows: array<int, float>, names: array<int, string>, total: float, natural: string, reversed: bool, reversed_rows: list<int>}>
     */
    public function controls(array $rows, LayoutProfile $profile, LineCatalogue $catalogue): array
    {
        $contras = new LineAggregator($catalogue, $this->taxonomy);
        $out = [];
        foreach (self::kinds() as $kind => $cfg) {
            $classes = array_map(fn ($c) => ImportNormalizer::text($c), (array) $cfg['main_classes']);
            $sign = $cfg['natural'] === 'debit' ? 1 : -1;
            $found = $names = [];
            foreach ($rows as $row) {
                if (($row['row_type'] ?? 'account') !== 'account' || ! in_array(ImportNormalizer::text($row['main_class'] ?? ''), $classes, true)) {
                    continue;
                }
                if ($contras->isContra($row['sub_class'] ?? null) || LineMapper::contraByWords($row)) {
                    continue;   // an allowance: deducted on its own, never a party
                }
                $net = $profile->closing($row);
                if ($net === null) {
                    continue;
                }
                $found[(int) $row['row']] = round($net, 2);
                $names[(int) $row['row']] = trim((string) ($row['account_name'] ?? ''));
            }
            if ($found === []) {
                continue;
            }
            $total = round(array_sum($found), 2);
            $out[$kind] = ['rows' => $found, 'names' => $names, 'total' => $total, 'natural' => $cfg['natural'],
                'reversed' => $total * $sign < -self::tolerance(),
                'reversed_rows' => array_keys(array_filter($found, fn ($v) => $v * $sign < -self::tolerance()))];
        }

        return $out;
    }

    /**
     * The receivables' allowances in the trial balance (contra accounts of the receivables' classes): row => its credit
     * balance (positive).
     *
     * @return array<int, float>
     */
    public function allowances(array $rows, LayoutProfile $profile, LineCatalogue $catalogue): array
    {
        $contras = new LineAggregator($catalogue, $this->taxonomy);
        $classes = array_map(fn ($c) => ImportNormalizer::text($c), (array) (self::kinds()['receivables']['main_classes'] ?? []));
        $out = [];
        foreach ($rows as $row) {
            if (($row['row_type'] ?? 'account') !== 'account' || ! in_array(ImportNormalizer::text($row['main_class'] ?? ''), $classes, true)) {
                continue;
            }
            if (! $contras->isContra($row['sub_class'] ?? null) && ! LineMapper::contraByWords($row)) {
                continue;
            }
            $net = $profile->closing($row);
            if ($net !== null && $net < -0.005) {
                $out[(int) $row['row']] = round(-$net, 2);
            }
        }

        return $out;
    }

    /**
     * The allowance re-measured by the accountant (2026-12-21: the approved statements of التوجه الحديث carry it at 97,134
     * against 367,819 in the trial balance, an expected-credit-loss adjustment): spread over the allowance accounts by
     * their balances, each account's new amount for the mapping (row => debit − credit) and the entry posting the
     * difference: a lower allowance is reversed (Dr allowance, Cr «رد خسائر الانخفاض»), a higher one charged (Dr
     * «خسائر الانخفاض», Cr allowance).
     *
     * @param array<int, float> $book allowances()
     * @return array{amounts: array<int, float>, entries: list<array>, book: float, target: float, difference: float}|null
     */
    public static function remeasure(array $book, mixed $target): ?array
    {
        $total = round(array_sum($book), 2);
        if ($book === [] || ! (is_int($target) || is_float($target)) || $target < 0 || $total <= 0) {
            return null;
        }
        $amounts = $lines = [];
        $left = round((float) $target, 2);
        $rows = array_keys($book);
        foreach ($rows as $i => $n) {
            $new = $i === count($rows) - 1 ? $left : round($target * $book[$n] / $total, 2);
            $left = round($left - $new, 2);
            $amounts[$n] = -$new;
            $delta = round($book[$n] - $new, 2);
            if (abs($delta) >= 0.005) {
                $lines[] = $delta > 0
                    ? [['row' => $n, 'line_key' => null, 'debit' => $delta, 'credit' => 0.0], ['row' => null, 'line_key' => 'is.impairment_reversals', 'debit' => 0.0, 'credit' => $delta]]
                    : [['row' => null, 'line_key' => 'is.impairment_losses', 'debit' => -$delta, 'credit' => 0.0], ['row' => $n, 'line_key' => null, 'debit' => 0.0, 'credit' => -$delta]];
            }
        }
        $ref = ['type' => 'input', 'key' => 'receivables.allowance'];

        return ['amounts' => $amounts, 'entries' => array_map(fn ($l) => ['kind' => 'allowance', 'origin' => 'user_input', 'ref' => $ref, 'lines' => $l], $lines),
            'book' => $total, 'target' => round((float) $target, 2), 'difference' => round($total - (float) $target, 2)];
    }

    /**
     * Reads the analyses again, asks for the missing ones and keeps the result on the report (saved only when it changed).
     *
     * @return bool whether the report's party analysis changed
     */
    public function refresh(FinancialReport $report, array $rows, LayoutProfile $profile, LineCatalogue $catalogue): bool
    {
        $company = $report->company;
        if ($company === null || $report->period_end === null) {
            return false;
        }
        $year = (int) $report->period_end->format('Y');
        $before = (array) ($report->party_analysis ?? []);
        $state = ['kinds' => [], 'decisions' => (array) ($before['decisions'] ?? []), 'requests' => (array) ($before['requests'] ?? [])];
        $related = $this->relatedParties($report);
        foreach ($this->controls($rows, $profile, $catalogue) as $kind => $control) {
            $cfg = self::kinds()[$kind];
            $files = $this->files($company, $year, $kind, $state['requests'][$kind] ?? null);
            $analysis = $this->analyse($files, $control, $cfg, $related);
            $analysis['kind'] = $kind;
            $analysis['tb'] = ['rows' => array_map(fn ($n) => ['row' => $n, 'name' => $control['names'][$n], 'balance' => $control['rows'][$n]], array_keys($control['rows'])),
                'total' => $control['total'], 'reversed' => $control['reversed'], 'reversed_rows' => $control['reversed_rows']];
            // On the other side with nothing to read: the client is asked, once (a request that exists is kept, answered or not).
            if ($analysis['status'] === 'none' && ($control['reversed'] || $control['reversed_rows'] !== [])) {
                $request = $this->ensureRequest($company, $year, $kind, $cfg);
                $state['requests'][$kind] = $request->id;
                $analysis['request'] = ['id' => $request->id, 'title' => $request->title, 'status' => $request->status];
            }
            $state['kinds'][$kind] = $analysis;
        }
        $strip = fn (array $s) => json_encode([$s['kinds'] ?? [], $s['requests'] ?? []]);
        if ($strip($state) === $strip($before)) {
            return false;
        }
        $report->party_analysis = $state;
        $report->save();

        return true;
    }

    /**
     * The spreadsheets that may hold a kind's analysis: on its section's requests of the year, or on the request made for it,
     * not sent back; the request named an analysis first, the newest first.
     *
     * @return list<ClientFile>
     */
    private function files(Company $company, int $year, string $kind, ?int $requestId): array
    {
        $cfg = self::kinds()[$kind];

        return ClientFile::withoutGlobalScopes()->where('company_id', $company->id)
            ->whereHas('documentRequest', fn ($q) => $q->withoutGlobalScopes()->where('year', $year)->where('status', '<>', DocumentRequest::RETURNED)
                ->where(fn ($q) => $q->where('section', $cfg['section'])->when($requestId !== null, fn ($q) => $q->orWhere('id', $requestId))))
            ->with(['documentRequest' => fn ($q) => $q->withoutGlobalScopes()])->orderByDesc('id')->get()
            ->sortByDesc(fn (ClientFile $f) => [array_filter($cfg['words'], fn ($w) => str_contains((string) $f->documentRequest?->title, $w)) !== [] ? 1 : 0, $f->id])
            ->values()->all();
    }

    /**
     * The best analysis among the files: one that ties to the trial balance first, then the newest.
     *
     * @param list<ClientFile> $files
     */
    public function analyse(array $files, array $control, array $cfg, array $related): array
    {
        $unreadable = [];
        $best = null;
        foreach ($files as $file) {
            $ext = strtolower(pathinfo((string) $file->path, PATHINFO_EXTENSION));
            if (! in_array($ext, (array) config('party_balances.extensions'), true) || ! Storage::disk('local')->exists($file->path)) {
                $unreadable[] = $file->original_name;
                continue;
            }
            foreach (PartyLedgerReader::read(Storage::disk('local')->path($file->path)) as $sheet) {
                $candidate = $this->tie($sheet, $control, $cfg, $related) + ['file' => ['id' => $file->id, 'name' => $file->original_name,
                    'download_url' => '/api/v1/clients/'.$file->company_id.'/files/'.$file->id.'/download',
                    'request' => $file->documentRequest ? ['id' => $file->documentRequest->id, 'title' => $file->documentRequest->title] : null]];
                if ($best === null || ($candidate['status'] === 'reconciled' && $best['status'] !== 'reconciled')
                    || ($candidate['status'] === $best['status'] && abs($candidate['difference']) < abs($best['difference']))) {
                    $best = $candidate;
                }
            }
        }

        return ($best ?? ['status' => 'none']) + ['unreadable' => $unreadable];
    }

    /**
     * One sheet against the trial balance: the side of a balance column, the accounts it ties to, each party's line, and the
     * reclassifications (row R: the control account the moves come out of, the largest of those it ties to).
     */
    public function tie(array $sheet, array $control, array $cfg, array $related): array
    {
        $natural = $cfg['natural'] === 'debit' ? 1 : -1;
        // A pair is debit − credit already; a balance column is the kind's natural side when positive, unless only the
        // other reading ties.
        $readings = $sheet['kind'] === 'pair' ? ['debit_credit' => 1] : ['natural_positive' => $natural, 'natural_negative' => -$natural];
        $targets = ['all' => $control['total']] + array_map(fn ($v) => $v, $control['rows']);
        $sum = array_sum(array_column($sheet['parties'], 'amount'));
        $pick = null;
        foreach ($readings as $reading => $sign) {
            foreach ($targets as $target => $tb) {
                $diff = round($sum * $sign - $tb, 2);
                if ($pick === null || abs($diff) < abs($pick['difference']) - 0.005) {
                    $pick = ['reading' => $reading, 'sign' => $sign, 'target' => $target, 'difference' => $diff];
                }
            }
        }
        $tolerance = self::tolerance();
        if (abs($pick['difference']) > $tolerance) {
            $pick = ['reading' => array_key_first($readings), 'sign' => reset($readings), 'target' => 'all', 'difference' => round($sum * reset($readings) - $control['total'], 2)];
        }
        $rows = $pick['target'] === 'all' ? array_keys($control['rows']) : [(int) $pick['target']];
        $from = $rows[0];
        foreach ($rows as $n) {
            if (abs($control['rows'][$n]) > abs($control['rows'][$from])) {
                $from = $n;
            }
        }

        $parties = [];
        $moves = [];
        foreach ($sheet['parties'] as $p) {
            $net = round($p['amount'] * $pick['sign'], 2);   // debit − credit
            $side = $net > 0 ? 'debit' : 'credit';
            $match = self::relatedMatch($p['name'], $related);
            $key = $match !== null ? "related_{$side}" : ($side === $cfg['natural'] ? 'natural' : 'opposite');
            $line = $cfg['lines'][$key];
            $parties[] = ['name' => $p['name'], 'code' => $p['code'], 'balance' => $net, 'side' => $side, 'line' => $line, 'key' => $key,
                'related' => $match, 'source_row' => $p['row']];
            if ($key !== 'natural') {
                $moves[$line] ??= ['line' => $line, 'key' => $key, 'amount' => 0.0, 'parties' => []];
                $moves[$line]['amount'] = round($moves[$line]['amount'] + $net, 2);
                $moves[$line]['parties'][] = $p['name'];
            }
        }
        $entries = [];
        foreach ($moves as $m) {
            $a = abs($m['amount']);
            if ($a < 0.005) {
                continue;
            }
            // Debit parties come out of the control account to their line (Dr line, Cr account); credit parties the reverse.
            $entries[] = ['key' => $m['key'], 'line' => $m['line'], 'amount' => $m['amount'], 'parties' => $m['parties'],
                'lines' => $m['amount'] > 0
                    ? [['row' => null, 'line_key' => $m['line'], 'debit' => $a, 'credit' => 0.0], ['row' => $from, 'line_key' => null, 'debit' => 0.0, 'credit' => $a]]
                    : [['row' => $from, 'line_key' => null, 'debit' => $a, 'credit' => 0.0], ['row' => null, 'line_key' => $m['line'], 'debit' => 0.0, 'credit' => $a]]];
        }
        $status = abs($pick['difference']) <= $tolerance ? 'reconciled' : 'difference';
        $out = ['status' => $status, 'sheet' => $sheet['sheet'], 'header_row' => $sheet['header_row'], 'columns' => $sheet['columns'], 'reading' => $pick['reading'],
            'tied_to' => $pick['target'] === 'all' ? 'all' : (int) $pick['target'], 'rows' => $rows, 'from_row' => $from,
            'analysis_total' => round($sum * $pick['sign'], 2), 'difference' => $pick['difference'],
            'parties' => $parties, 'entries' => $entries,
            'counts' => ['parties' => count($parties), 'opposite' => count(array_filter($parties, fn ($p) => $p['key'] === 'opposite')),
                'related' => count(array_filter($parties, fn ($p) => $p['related'] !== null))]];
        $out['fingerprint'] = sha1(json_encode([$out['parties'], $out['entries'], $out['rows'], $control['total']]));

        return $out;
    }

    /**
     * The related parties known for the company, each with where it was found: last year's statements' note, last year's
     * report's list, this year's list, the articles' partners, the partners' table.
     *
     * @return list<array{name: string, source: string, detail: ?string}>
     */
    public function relatedParties(FinancialReport $report): array
    {
        $out = [];
        $add = function (?string $name, string $source, ?string $detail = null) use (&$out) {
            $name = trim((string) $name);
            if ($name !== '' && self::tokens($name) !== []) {
                $out[] = ['name' => $name, 'source' => $source, 'detail' => $detail];
            }
        };
        $file = $report->prior_figures['file'] ?? null;
        if (is_array($file) && isset($file['document'])) {
            try {
                foreach (PriorPdf\RelatedParties::read($file, $report->prior_figures['rows'] ?? [])['parties'] ?? [] as $p) {
                    $add($p['name'], 'prior_statements', trim(($p['relationship'] ?? '').(isset($p['page']) ? ' — ص '.$p['page'] : '')) ?: null);
                }
            } catch (\Throwable) {
                // a prior file read before the note's reader: nothing from it
            }
        }
        foreach ((array) ($report->priorReport?->inputs['related_parties'] ?? []) as $p) {
            $add(is_array($p) ? ($p['name'] ?? null) : null, 'prior_report', is_array($p) ? ($p['relationship'] ?? null) : null);
        }
        foreach ((array) ($report->inputs['related_parties'] ?? []) as $p) {
            $add(is_array($p) ? ($p['name'] ?? null) : null, 'related_parties_note', is_array($p) ? ($p['relationship'] ?? null) : null);
        }
        foreach ((array) ($report->company?->profile['articles']['partners'] ?? []) as $p) {
            $add(is_array($p) ? ($p['name'] ?? null) : null, 'articles', null);
        }
        foreach ((array) ($report->inputs['partners'] ?? []) as $p) {
            $add(is_array($p) ? ($p['name'] ?? null) : null, 'partners', null);
        }

        return $out;
    }

    /** A party's name among the related parties: the same words, or all of the shorter name's (two at least, or one long). */
    public static function relatedMatch(string $name, array $related): ?array
    {
        $mine = self::tokens($name);
        if ($mine === []) {
            return null;
        }
        foreach ($related as $r) {
            $theirs = self::tokens($r['name']);
            if ($theirs === []) {
                continue;
            }
            [$short, $long] = count($mine) <= count($theirs) ? [$mine, $theirs] : [$theirs, $mine];
            $enough = count($short) >= 2 || mb_strlen($short[0]) >= 5;
            if ($mine === $theirs || ($enough && array_diff($short, $long) === [])) {
                return $r;
            }
        }

        return null;
    }

    /** A name's distinguishing words: normalised, the company forms («شركة»، «المحدودة»، co., ltd) left out, sorted. */
    private static function tokens(string $name): array
    {
        $stop = ['شركه', 'شركة', 'مؤسسه', 'مؤسسة', 'محدوده', 'محدودة', 'ذات', 'مسؤوليه', 'مسئوليه', 'مسؤولية', 'ذ', 'م', 'مساهمه', 'مقفله',
            'co', 'company', 'ltd', 'llc', 'est', 'inc', 'the', 'and', 'for', 'of', 'بن', 'ابن', 'عبد'];
        $words = array_values(array_unique(array_filter(explode(' ', ImportNormalizer::text($name)),
            fn ($w) => $w !== '' && ! in_array($w, $stop, true) && ! is_numeric($w))));
        sort($words);

        return $words;
    }

    /** The request asking for a kind's analysis: the one made before (by its title), else a new one in the kind's section. */
    private function ensureRequest(Company $company, int $year, string $kind, array $cfg): DocumentRequest
    {
        $period = Workspace::periodOf($company, $year);
        $title = Workspace::checklistTitle($cfg['request'], $period['end'], $year);
        $existing = DocumentRequest::withoutGlobalScopes()->where('company_id', $company->id)->where('year', $year)->where('title', $title)->first();

        return $existing ?? $this->workspace->addRequest($company, $year, $cfg['section'], $title, 'excel', false, null);
    }

    /**
     * What the statements apply: for each kind whose reclassification the accountant accepted (and whose analysis is still
     * the one accepted and ties): the control accounts that stay on their own line, with their amount after the moves
     * (row => debit − credit), and the entries' lines.
     *
     * @return array{analysed: array<int, float>, entries: list<array{kind: string, lines: list<array>}>}
     */
    public static function accepted(?array $state): array
    {
        $out = ['analysed' => [], 'entries' => []];
        foreach ((array) ($state['kinds'] ?? []) as $kind => $a) {
            if (! self::isAccepted($state, $kind)) {
                continue;
            }
            $balances = array_column($a['tb']['rows'] ?? [], 'balance', 'row');
            foreach ($a['rows'] as $n) {
                $out['analysed'][(int) $n] = (float) ($balances[$n] ?? 0.0);
            }
            foreach ($a['entries'] as $e) {
                $out['analysed'][(int) $a['from_row']] = round($out['analysed'][(int) $a['from_row']] - (float) $e['amount'], 2);
                $out['entries'][] = ['kind' => $kind, 'lines' => $e['lines']];
            }
        }

        return $out;
    }

    /**
     * The related parties found in the accepted analyses, into the related-parties note's list: a party already listed (last
     * year's note, the articles) takes this year's balance from the analysis; one not listed is added. `party_cy`: the
     * balance by table (due_from / due_to), positive.
     */
    public static function intoRelatedParties(array $parties, ?array $state): array
    {
        foreach ((array) ($state['kinds'] ?? []) as $kind => $a) {
            if (! self::isAccepted($state, $kind)) {
                continue;
            }
            foreach ($a['parties'] as $p) {
                if ($p['related'] === null) {
                    continue;
                }
                $table = $p['side'] === 'debit' ? 'due_from' : 'due_to';
                $at = null;
                foreach ($parties as $i => $listed) {
                    $name = (string) ($listed['name'] ?? '');
                    if ($name !== '' && self::relatedMatch($p['name'], [['name' => $name]]) !== null) {
                        $at = $i;
                        break;
                    }
                }
                if ($at === null) {
                    $parties[] = ['name' => $p['name'], 'relationship' => $p['related']['source'] === 'articles' ? 'شريك' : null, 'nature' => null, 'rows' => [],
                        'source' => 'party_analysis'];
                    $at = array_key_last($parties);
                }
                $parties[$at]['party_cy'][$table] = round(($parties[$at]['party_cy'][$table] ?? 0.0) + abs($p['balance']), 2);
                $parties[$at]['party_kind'] = $kind;
            }
        }

        return $parties;
    }

    /** Whether a kind's reclassification is accepted for the analysis as it is now. */
    public static function isAccepted(?array $state, string $kind): bool
    {
        $a = $state['kinds'][$kind] ?? null;
        $d = $state['decisions'][$kind] ?? null;

        return $a !== null && ($a['status'] ?? null) === 'reconciled' && ($d['status'] ?? null) === 'accepted' && ($d['fingerprint'] ?? null) === ($a['fingerprint'] ?? null);
    }

    /**
     * The checks a report shows about its parties (CurrentYearStatements): an account on its other side waiting for its
     * analysis; an analysis that doesn't tie; a reclassification waiting for the accountant; one applied; one accepted on an
     * analysis that changed since.
     */
    public static function checks(?array $state, array $controls, LineCatalogue $catalogue): array
    {
        $checks = [];
        $label = fn (string $kind) => ReportChecks::msg("party_kind_{$kind}");
        foreach ($controls as $kind => $control) {
            $a = $state['kinds'][$kind] ?? ['status' => 'none'];
            $cfg = self::kinds()[$kind];
            $line = $cfg['lines']['natural'];
            $odd = $control['reversed'] || $control['reversed_rows'] !== [];
            $base = ['line_key' => $line, 'rows' => array_keys($control['rows']), 'party_kind' => $kind];
            if ($a['status'] === 'none') {
                if ($odd) {
                    $checks[] = ReportChecks::make('party_analysis_needed', 'warning', null, $control['total'], null,
                        ReportChecks::msg('party_analysis_needed', ['kind' => $label($kind), 'amount' => ReportChecks::money(abs($control['total'])),
                            'side' => ReportChecks::msg('party_side_'.($control['total'] >= 0 ? 'debit' : 'credit')),
                            'request' => (string) ($a['request']['title'] ?? $cfg['request']),
                            'unreadable' => ($a['unreadable'] ?? []) === [] ? '' : ReportChecks::msg('party_unreadable', ['files' => implode('، ', $a['unreadable'])])]), $base);
                }
                continue;
            }
            $file = (string) ($a['file']['name'] ?? '');
            if ($a['status'] === 'difference') {
                $checks[] = ReportChecks::make('party_analysis_difference', 'warning', $control['total'], $a['analysis_total'], $a['difference'],
                    ReportChecks::msg('party_analysis_difference', ['kind' => $label($kind), 'file' => $file, 'analysis' => ReportChecks::money($a['analysis_total']),
                        'tb' => ReportChecks::money($control['total']), 'difference' => ReportChecks::money(abs($a['difference']))]), $base);
                continue;
            }
            $moves = implode('، ', array_map(fn ($e) => ReportChecks::money(abs($e['amount'])).' → «'.$catalogue->label($e['line']).'» ('.implode('، ', array_slice($e['parties'], 0, 3)).(count($e['parties']) > 3 ? '…' : '').')', $a['entries']));
            $related = array_values(array_filter($a['parties'], fn ($p) => $p['related'] !== null));
            $relatedText = $related === [] ? '' : ReportChecks::msg('party_related_found', ['parties' => \App\Support\Phrase::join(array_map(
                fn ($p) => \App\Support\Phrase::join([$p['name'].' (', ReportChecks::msg('party_source_'.$p['related']['source']), ')'], ''), array_slice($related, 0, 4)), '، ')]);
            $decision = $state['decisions'][$kind] ?? null;
            if ($a['entries'] === []) {
                $checks[] = ReportChecks::make('party_analysis_clean', 'info', null, null, null,
                    ReportChecks::msg('party_analysis_clean', ['kind' => $label($kind), 'file' => $file, 'count' => $a['counts']['parties']]), $base);
            } elseif (self::isAccepted($state, $kind)) {
                $checks[] = ReportChecks::make('party_reclass_applied', 'info', null, null, null,
                    ReportChecks::msg('party_reclass_applied', ['kind' => $label($kind), 'file' => $file, 'moves' => $moves, 'related' => $relatedText]), $base);
            } else {
                $stale = ($decision['status'] ?? null) === 'accepted';
                $checks[] = ReportChecks::make($stale ? 'party_reclass_stale' : 'party_reclass_pending', 'warning', null, null, null,
                    ReportChecks::msg($stale ? 'party_reclass_stale' : 'party_reclass_pending', ['kind' => $label($kind), 'file' => $file,
                        'count' => $a['counts']['parties'], 'opposite' => $a['counts']['opposite'], 'moves' => $moves, 'related' => $relatedText]), $base);
            }
        }

        return $checks;
    }
}
