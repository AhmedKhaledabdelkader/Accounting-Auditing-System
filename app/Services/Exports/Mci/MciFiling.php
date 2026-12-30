<?php

namespace App\Services\Exports\Mci;

use App\Models\AuditPlan;
use App\Models\FinancialReport;
use App\Models\FinancialReportVersion;
use Carbon\CarbonImmutable;
use RuntimeException;
use Throwable;

/**
 * The Ministry of Commerce «قوائم» workbook (MCI iFile, 2026-12-27) of a version of the statements: its figures, the filing
 * information and the auditor's report details put in the official template, with what the auditor should see first: each
 * line next to where it went, our totals against the workbook's, and what stops the file (a figure with no place, a total
 * that differs, a statement that doesn't balance, a missing registration number).
 *
 * The template is never rebuilt (XlsxPatch): the iFile add-in finds it as it was published.
 */
final class MciFiling
{
    private const TOLERANCE = 1.0;   // riyals: our figures are whole riyals; one riyal of rounding is not a difference

    private array $cfg;
    private XlsxPatch $book;
    /** @var array<string, array<string, list<array{row: int, role: string}>>> statement → element → its rows */
    private array $index = [];
    /** @var array<string, array<string, array{0: float, 1: string}>> sheet → coord → [factor, the total that adds it] */
    private array $parents = [];
    /** @var array<string, array<string, float>> sheet → coord → what we write (summed) */
    private array $writes = [];
    private array $checks = [];

    /**
     * @param array<string, string> $choices our line → the element the auditor chose for it
     * @return array{lines: list<array>, totals: list<array>, equity: list<array>, checks: list<array>, blocking: bool, template: array, file?: string}
     */
    public function build(FinancialReport $report, FinancialReportVersion $version, array $choices = [], bool $withFile = false): array
    {
        $this->cfg = config('mci');
        $template = $this->cfg['templates'][$this->cfg['template']];
        $path = resource_path($template['file']);
        if (! is_file($path)) {
            throw new RuntimeException('The MCI template is not on the server.');
        }
        $this->book = new XlsxPatch($path);
        $this->checks = $this->writes = $this->parents = $this->index = [];
        $p = $version->exportPayload();
        $comparative = ($p['comparative']['source'] ?? 'none') !== 'first_year';

        foreach (['financial_position', 'profit_or_loss', 'oci', 'cash_flows', 'changes_in_equity'] as $s) {
            $this->indexSheet($s);
        }
        $this->clearSample();

        // Lines.
        $rows = [];
        foreach (['financial_position', 'comprehensive_income', 'cash_flows'] as $statement) {
            foreach ($p['statements'][$statement] ?? [] as $r) {
                if (isset($r['key']) && ($r['type'] ?? null) !== 'heading') {
                    $rows[$r['key']] = $r + ['statement' => $statement];
                }
            }
        }
        // Last year's cash flows not prepared (no opening balance sheet of that year): the workbook's comparative column of the
        // cash flow statement is the auditor's to complete in iFile (it starts from last year's profit, taken from the income
        // statement), not a difference.
        $cfCmpMissing = $comparative && ! array_filter($rows, fn ($r, $k) => str_starts_with($k, 'cf.') && ($r['type'] ?? null) !== 'total' && self::amount($r, 'comparative') !== null, ARRAY_FILTER_USE_BOTH);
        $lines = [];
        $missing = 0;
        foreach ($rows as $key => $r) {
            if (isset($this->cfg['totals'][$key]) || in_array($key, $this->cfg['skip'], true) || ($r['type'] ?? null) === 'total') {
                continue;
            }
            $cur = self::amount($r, 'current');
            $cmp = $comparative ? self::amount($r, 'comparative') : null;
            $missing += ($cur === null ? 1 : 0) + ($comparative && $cmp === null && ! ($cfCmpMissing && str_starts_with($key, 'cf.')) ? 1 : 0);
            $map = $this->cfg['lines'][$key] ?? null;
            $zero = abs($cur ?? 0) < 0.5 && abs($cmp ?? 0) < 0.5;
            if ($map === null) {
                if (! $zero) {
                    $lines[] = $this->line($key, $r, $cur, $cmp, null, null, []);
                    $this->check('error', 'unmapped', 'البند «'.$this->label($r).'» له رصيد وليس له مكان في ملف قوائم. راجع تصنيفه في القوائم، أو أرسل تذكرة دعم لنضيف مكانه.', $key);
                }
                continue;
            }
            [$sheet, $default, $others] = $map;
            $element = in_array($choices[$key] ?? null, [$default, ...$others], true) ? $choices[$key] : $default;
            $target = $this->cell($sheet, $element, 0);
            if ($target === null) {
                $this->check('error', 'element_missing', 'البند «'.$this->label($r).'» يذهب إلى عنصر غير موجود في هذا الإصدار من ملف قوائم.', $key);
                continue;
            }
            // A cell the workbook takes from another sheet (the profit) is not written: the totals check it.
            if (! isset($this->cfg['links'][$sheet][explode('@', $element)[0]])) {
                $this->add($sheet, $this->cfg['columns']['current'].$target, $cur);
                if ($comparative) {
                    $this->add($sheet, $this->cfg['columns']['comparative'].$target, $cmp);
                }
            }
            if (! $zero) {
                $lines[] = $this->line($key, $r, $cur, $cmp, $sheet, $element, [$default, ...$others], isset($choices[$key]) && $element === $choices[$key], ($map[3] ?? null) === 'review');
                if (($map[3] ?? null) === 'review' && ! isset($choices[$key])) {
                    $this->check('info', 'review', 'وضعنا «'.$this->label($r).'» في «'.$this->elementLabel($sheet, $element).'». غيّره إذا كان بندًا آخر أنسب.', $key);
                }
            }
        }
        $equity = $this->equity($p['statements']['changes_in_equity'] ?? null, $comparative);

        foreach ($this->writes as $sheet => $cells) {
            foreach ($cells as $coord => $v) {
                if (abs($v) < 0.5 || $this->book->formula($this->sheet($sheet), $coord) !== null) {
                    continue;   // nothing there: the cell stays empty, as iFile leaves an element not reported
                }
                $this->book->set($this->sheet($sheet), $coord, (int) round($v * $this->factor($sheet, $coord)));
            }
        }
        $values = $this->evaluate();

        // Our totals against the workbook's.
        $totals = [];
        foreach ($this->cfg['totals'] as $key => [$sheet, $element]) {
            $row = $this->cell($sheet, $element, 0);
            if ($row === null || ! isset($rows[$key])) {
                continue;
            }
            foreach (['current', 'comparative'] as $year) {
                if ($year === 'comparative' && (! $comparative || ($cfCmpMissing && $sheet === 'cash_flows'))) {
                    continue;
                }
                $ours = self::amount($rows[$key], $year) ?? 0.0;
                $theirs = $values[$sheet][$this->cfg['columns'][$year].$row] ?? 0.0;
                $ok = abs($ours - $theirs) <= self::TOLERANCE;
                $totals[] = ['key' => $key, 'label_ar' => $this->label($rows[$key]), 'year' => $year, 'ours' => $ours, 'mci' => $theirs, 'difference' => round($ours - $theirs), 'ok' => $ok];
                if (! $ok) {
                    $this->check('error', 'total_differs', '«'.$this->label($rows[$key]).'» '.($year === 'current' ? 'للسنة الحالية' : 'لسنة المقارنة').' في ملف قوائم '.number_format($theirs).' وفي القوائم '.number_format($ours).'.', $key);
                }
            }
        }
        foreach ($equity['closing'] as $c) {
            $theirs = $values['changes_in_equity'][$c['coord']] ?? 0.0;
            $ok = abs($c['ours'] - $theirs) <= self::TOLERANCE;
            $totals[] = ['key' => 'soce.'.$c['column'], 'label_ar' => 'رصيد آخر السنة - '.$c['label_ar'], 'year' => $c['year'], 'ours' => $c['ours'], 'mci' => $theirs, 'difference' => round($c['ours'] - $theirs), 'ok' => $ok];
            if (! $ok) {
                $this->check('error', 'equity_differs', 'رصيد آخر السنة في «'.$c['label_ar'].'» بقائمة التغيرات في حقوق الملكية لا يطابق القوائم.', null);
            }
        }
        foreach (['current', 'comparative'] as $year) {
            if ($year === 'comparative' && ! $comparative) {
                continue;
            }
            $a = isset($rows['sofp.total_assets']) ? self::amount($rows['sofp.total_assets'], $year) : null;
            $b = isset($rows['sofp.total_equity_and_liabilities']) ? self::amount($rows['sofp.total_equity_and_liabilities'], $year) : null;
            if ($a !== null && $b !== null && abs($a - $b) > self::TOLERANCE) {
                $this->check('error', 'unbalanced', 'قائمة المركز المالي غير متوازنة '.($year === 'current' ? 'للسنة الحالية' : 'لسنة المقارنة').': الفرق '.number_format($a - $b).'.', null);
            }
        }
        if ($cfCmpMissing) {
            $this->check('warning', 'cash_flows_comparative', 'قائمة التدفقات النقدية لسنة المقارنة غير مُعدّة في القوائم، فبقي عمودها في ملف قوائم بصافي الربح فقط. أكملها في iFile.', null);
        }
        if ($missing > 0) {
            $this->check('warning', 'missing_figures', "في القوائم {$missing} رقمًا ناقصًا، وكُتبت في ملف قوائم صفرًا.", null);
        }
        if (($p['kind'] ?? 'draft') !== 'final') {
            $this->check('warning', 'draft', 'هذه نسخة مسودة من القوائم. الأفضل أن يُصدَّر ملف قوائم من النسخة النهائية.', null);
        }

        $this->filing($report, $p, $comparative);
        $this->auditor($report, $p);

        $blocking = (bool) array_filter($this->checks, fn ($c) => $c['level'] === 'error');
        $out = ['lines' => $lines, 'totals' => $totals, 'equity' => $equity['rows'], 'checks' => $this->checks, 'blocking' => $blocking,
            'template' => ['key' => $this->cfg['template'], 'label_ar' => $template['label_ar'], 'taxonomy' => $template['taxonomy']],
            'comparative' => $comparative];
        if ($withFile && ! $blocking) {
            foreach ($values as $sheet => $cells) {
                foreach ($cells as $coord => $v) {
                    if ($this->book->formula($this->sheet($sheet), $coord) !== null) {
                        $this->book->cached($this->sheet($sheet), $coord, $v);
                    }
                }
            }
            $out['file'] = $this->book->save();
        }

        return $out;
    }

    /* ---------- the template ---------- */

    private function sheet(string $key): string
    {
        return $this->cfg['sheets'][$key];
    }

    /** Each element's rows (column A: `…xsd#mci-sas_Name@…/role/terseLabel`), and the factor each cell is added with. */
    private function indexSheet(string $key): void
    {
        $name = $this->sheet($key);
        $col = $this->cfg['columns']['element'];
        $cells = $this->book->cells($name);
        foreach ($cells as $coord => [$value]) {
            if (! preg_match('/^'.$col.'(\d+)$/', $coord, $m) || ! is_string($value) || ! str_contains($value, '#')) {
                continue;
            }
            $local = explode('#', $value, 2)[1];
            $role = '';
            if (str_contains($local, '@')) {
                [$local, $role] = explode('@', $local, 2);
                $role = basename(rtrim($role, '/'));
            }
            $local = preg_replace('/^mci-[a-z]+_/', '', $local);
            $this->index[$key][$local][] = ['row' => (int) $m[1], 'role' => $role];
        }
        // A cell's parent: the formula of its column that adds it up, with its factor (−1: the workbook takes it away).
        foreach ($cells as $coord => [, $formula]) {
            if ($formula === null || ! ($terms = self::terms($formula))) {
                continue;
            }
            $column = preg_replace('/\d+$/', '', $coord);
            foreach ($terms as [$factor, $ref]) {
                if (preg_replace('/\d+$/', '', $ref) === $column && ! isset($this->parents[$key][$ref])) {
                    $this->parents[$key][$ref] = [$factor, $coord];
                }
            }
        }
    }

    /** The row of an element (`Name` or `Name@role`), its n-th occurrence (the equity sheet's tables). */
    private function cell(string $sheet, string $element, int $occurrence): ?int
    {
        [$name, $role] = array_pad(explode('@', $element, 2), 2, null);
        $hits = $this->index[$sheet][$name] ?? [];
        if ($role !== null) {
            $hits = array_values(array_filter($hits, fn ($h) => $h['role'] === $role));
        }

        return $hits[$occurrence]['row'] ?? null;
    }

    /**
     * The sign a cell reaches the sheet's last total with: the factors along the totals that add it up, to the one nothing
     * adds (a cost: +1 into total expenses, −1 into the profit, so −1). Our figures add up to our totals as they are.
     */
    private function factor(string $sheet, string $coord, int $depth = 0): float
    {
        $parent = $this->parents[$sheet][$coord] ?? null;
        if ($parent === null || $depth > 50) {
            return 1.0;
        }

        return $parent[0] * $this->factor($sheet, $parent[1], $depth + 1);
    }

    /** The template's own example figures out: every number typed in a statement's year columns. */
    private function clearSample(): void
    {
        foreach (['financial_position', 'profit_or_loss', 'oci', 'cash_flows', 'changes_in_equity'] as $key) {
            $name = $this->sheet($key);
            $first = XlsxPatch::column($key === 'changes_in_equity' ? $this->cfg['equity']['first_column'] : $this->cfg['columns']['current']);
            $last = XlsxPatch::column($key === 'changes_in_equity' ? $this->cfg['equity']['last_column'] : $this->cfg['columns']['comparative']);
            $rows = [];
            foreach ($this->index[$key] as $hits) {
                foreach ($hits as $h) {
                    $rows[$h['row']] = true;
                }
            }
            foreach ($this->book->cells($name) as $coord => [$value, $formula]) {
                preg_match('/^([A-Z]+)(\d+)$/', $coord, $m);
                $c = XlsxPatch::column($m[1]);
                if ($formula === null && $value !== null && isset($rows[(int) $m[2]]) && $c >= $first && $c <= $last && is_float($value)) {
                    $this->book->set($name, $coord, null);
                }
            }
        }
    }

    private function add(string $sheet, string $coord, ?float $v): void
    {
        $this->writes[$sheet][$coord] = ($this->writes[$sheet][$coord] ?? 0.0) + ($v ?? 0.0);
    }

    /**
     * Every formula of the statement sheets worked out (the template's are sums of cells times ±1): the totals we check, and
     * the values the file shows before Excel recalculates.
     *
     * @return array<string, array<string, float>>
     */
    private function evaluate(): array
    {
        $out = [];
        foreach (['financial_position', 'profit_or_loss', 'oci', 'cash_flows', 'changes_in_equity'] as $key) {
            $cells = $this->book->cells($this->sheet($key));
            $memo = [];
            foreach ($this->cfg['links'][$key] ?? [] as $element => [$from, $fromElement]) {
                $row = $this->cell($key, $element, 0);
                $src = $this->cell($from, $fromElement, 0);
                if ($row !== null && $src !== null) {
                    foreach (['current', 'comparative'] as $year) {
                        $col = $this->cfg['columns'][$year];
                        $memo[$col.$row] = $out[$from][$col.$src] ?? 0.0;
                        $out[$key][$col.$row] = $memo[$col.$row];
                    }
                }
            }
            $calc = function (string $coord, int $depth = 0) use (&$calc, &$memo, $cells): float {
                if (isset($memo[$coord])) {
                    return $memo[$coord];
                }
                [$value, $formula] = $cells[$coord] ?? [null, null];
                if ($formula === null || $depth > 200) {
                    return $memo[$coord] = is_float($value) ? $value : 0.0;
                }
                $terms = self::terms($formula);
                if ($terms === null) {
                    return $memo[$coord] = is_float($value) ? $value : 0.0;
                }
                $sum = 0.0;
                foreach ($terms as [$f, $ref]) {
                    $sum += $f * $calc($ref, $depth + 1);
                }

                return $memo[$coord] = $sum;
            };
            foreach ($cells as $coord => [, $formula]) {
                if ($formula !== null && self::terms($formula) !== null) {
                    $out[$key][$coord] = $calc($coord);
                }
            }
            foreach ($cells as $coord => [$value, $formula]) {
                if ($formula === null && is_float($value)) {
                    $out[$key][$coord] ??= $value;
                }
            }
        }

        return $out;
    }

    /** `=1*G24+-1*G25` → [[1, G24], [-1, G25]]; null for any formula that is not a plain sum. @return ?list<array{0: float, 1: string}> */
    private static function terms(string $formula): ?array
    {
        $f = ltrim(str_replace(['$', ' '], '', $formula), '=');
        if ($f === '' || ! preg_match('/^(?:[+-]*(?:\d+(?:\.\d+)?\*)?[A-Z]{1,3}\d+)+$/', $f)) {
            return null;
        }
        preg_match_all('/([+-]*)(?:(\d+(?:\.\d+)?)\*)?([A-Z]{1,3}\d+)/', $f, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $t) {
            $factor = $t[2] !== '' ? (float) $t[2] : 1.0;
            $out[] = [substr_count($t[1], '-') % 2 === 1 ? -$factor : $factor, $t[3]];
        }

        return $out;
    }

    /* ---------- changes in equity ---------- */

    /** @return array{rows: list<array>, closing: list<array>} */
    private function equity(?array $soce, bool $comparative): array
    {
        $out = ['rows' => [], 'closing' => []];
        if ($soce === null) {
            return $out;
        }
        $cfg = $this->cfg['equity'];
        $labels = array_column($soce['columns'] ?? [], 'label_ar', 'key');
        foreach (['comparative' => 0, 'current' => 1] as $year => $table) {
            if ($year === 'comparative' && ! $comparative) {
                continue;
            }
            $closingByCol = [];
            foreach ($soce[$year] ?? [] as $r) {
                $rowKey = $r['key'] ?? null;
                if ($rowKey === 'closing') {
                    foreach ($cfg['columns'] as $col => $letter) {
                        $closingByCol[$letter] = ($closingByCol[$letter] ?? 0.0) + (self::cellAmount($r, $col) ?? 0.0);
                    }
                    $closingByCol[$cfg['total_column']] = self::cellAmount($r, 'total') ?? array_sum($closingByCol);
                    continue;
                }
                if ($rowKey === null || in_array($rowKey, $cfg['computed'], true)) {
                    continue;
                }
                $element = $cfg['rows'][$rowKey] ?? null;
                $row = $element ? $this->cell('changes_in_equity', $element, $table) : null;
                // This year's opening is last year's closing in the workbook (a formula). With no comparative year, the
                // opening goes in last year's table as its opening, so that it carries over.
                $first = $row !== null ? $this->book->formula($this->sheet('changes_in_equity'), $cfg['first_column'].$row) : null;
                if ($rowKey === 'opening' && $year === 'current' && $first !== null) {
                    $row = $comparative ? null : $this->cell('changes_in_equity', $element, 0);
                    if ($row === null) {
                        continue;   // it comes from last year's closing, which the totals check
                    }
                }
                $any = false;
                foreach ($cfg['columns'] as $col => $letter) {
                    $v = self::cellAmount($r, $col);
                    if ($v === null || abs($v) < 0.5) {
                        continue;
                    }
                    $any = true;
                    if ($row !== null) {
                        $this->add('changes_in_equity', $letter.$row, $v);
                    }
                }
                foreach (array_keys((array) ($r['cells'] ?? [])) as $col) {
                    if ($col !== 'total' && ! isset($cfg['columns'][$col]) && abs(self::cellAmount($r, $col) ?? 0) >= 0.5) {
                        $this->check('error', 'equity_column', 'عمود «'.($labels[$col] ?? $col).'» في قائمة التغيرات في حقوق الملكية ليس له مكان في ملف قوائم.', null);
                    }
                }
                if ($any) {
                    $out['rows'][] = ['key' => $rowKey, 'year' => $year, 'label_ar' => (string) ($r['label_ar'] ?? $rowKey),
                        'element' => $element, 'element_label' => $row !== null ? $this->elementLabel('changes_in_equity', $element) : null];
                    if ($row === null) {
                        $this->check('error', 'equity_row', 'حركة «'.($r['label_ar'] ?? $rowKey).'» في قائمة التغيرات في حقوق الملكية ليس لها مكان في ملف قوائم.', null);
                    }
                }
            }
            $closingRow = $this->cell('changes_in_equity', $cfg['closing'], $table);
            if ($closingRow !== null) {
                foreach ($closingByCol as $letter => $v) {
                    $label = $letter === $cfg['total_column'] ? 'الإجمالي' : implode(' + ', array_map(fn ($c) => $labels[$c], array_filter(array_keys($cfg['columns'], $letter, true), fn ($c) => isset($labels[$c]))));
                    if ($letter === $cfg['total_column'] || abs($v) >= 0.5) {
                        $out['closing'][] = ['column' => $letter, 'label_ar' => $label, 'year' => $year, 'coord' => $letter.$closingRow, 'ours' => $v];
                    }
                }
            }
        }

        return $out;
    }

    /* ---------- filing information and the auditor's report ---------- */

    private function filing(FinancialReport $report, array $p, bool $comparative): void
    {
        $c = $report->company;
        $name = $this->sheet('input');
        $at = fn (string $element) => $this->row($name, $element);
        $number = trim((string) ($c?->unified_number ?: $c?->cr_number));
        if ($number === '') {
            $this->check('error', 'no_number', 'الرقم الموحد للمنشأة غير مسجل في بيانات العميل، وهو إلزامي في ملف قوائم.', null);
        }
        $start = CarbonImmutable::parse($p['period_start']);
        $end = CarbonImmutable::parse($p['period_end']);
        $cmpEnd = isset($p['comparative_end']) ? CarbonImmutable::parse($p['comparative_end']) : $start->subDay();
        $cmpStart = isset($p['comparative_start']) ? CarbonImmutable::parse($p['comparative_start']) : $cmpEnd->subYear()->addDay();
        $legal = $this->cfg['legal_entities'][$c?->legal_form ?? 'llc'] ?? $this->cfg['legal_entities']['llc'];
        if (! in_array($legal, $this->cfg['known_answers'], true)) {
            $this->check('warning', 'legal_entity', "الكيان القانوني كُتب «{$legal}». تأكد أنه نفس اختيار القائمة في iFile.", null);
        }
        $currency = \App\Support\Currency::normalize($c?->currency ?? ($p['company']['currency'] ?? null));
        if ($currency !== 'SAR') {
            $this->check('warning', 'currency', "عملة العرض {$currency}: راجع وحدة العملة في iFile قبل إنشاء الملف.", null);
        }
        $values = [
            'CommercialRegistrationNumber' => $number,
            'NameOfCompany' => (string) ($c?->name_ar ?? ($p['company']['name_ar'] ?? '')),
            'LegalEntity' => $legal,
            'TypeOfCalendarFollowed' => 'ميلادي',
            'TypeOfFiling' => 'سنوية',
            'CurrentReportingPeriodStartDate' => $start->format('d/M/Y'),
            'CurrentReportingPeriodEndDate' => $end->format('d/M/Y'),
            'PreviousReportingPeriodStartDate' => $cmpStart->format('d/M/Y'),
            'PreviousReportingPeriodEndDate' => $cmpEnd->format('d/M/Y'),
            'NatureOfFinancialStatements' => 'منفصل',
            'AuditStatusOfFinancialStatements' => 'مدققة للسنوية',
            'DescriptionOfPresentationCurrencyUsedInFiling' => $currency,
            'LevelOfRoundingForMonetaryValues' => 'فعلي',
            'WhetherCompanyIsPreparingFinancialStatementsForFirstTimeSinceEstablishment' => $comparative ? $this->cfg['no'] : $this->cfg['yes'],
        ];
        if (! $comparative) {
            $this->check('info', 'first_time', 'لا توجد أرقام مقارنة، فأُجيب «هل الشركة تعد القوائم المالية للمرة الأولى منذ تأسيسها» بـ«نعم». غيّرها في iFile إن لم يكن ذلك صحيحًا.', null);
        }
        foreach ($values as $element => $v) {
            if (($row = $at($element)) !== null) {
                $this->book->set($name, $this->cfg['columns']['current'].$row, $v);
            }
        }
        // StartUp: the periods the statement sheets' headings read, and the answers it keeps of the first sheet.
        $s = $this->sheet('startup');
        if ($this->book->hasSheet($s)) {
            foreach (['G8' => $start, 'G9' => $end, 'D10' => $cmpStart, 'D11' => $cmpEnd] as $coord => $d) {
                $this->book->set($s, $coord, $d->format('d-M-Y'));
            }
            foreach (['O8' => $start, 'O9' => $end, 'O10' => $cmpStart, 'O11' => $cmpEnd] as $coord => $d) {
                $this->book->set($s, $coord, $d->format('d/m/Y'));
            }
            foreach (['D16' => $number, 'D17' => $values['NameOfCompany'], 'D18' => $legal, 'D20' => $currency, 'D22' => $values['WhetherCompanyIsPreparingFinancialStatementsForFirstTimeSinceEstablishment']] as $coord => $v) {
                $this->book->set($s, $coord, $v);
            }
        }
    }

    private function auditor(FinancialReport $report, array $p): void
    {
        $name = $this->sheet('auditor');
        $col = $this->cfg['columns']['comparative'];   // the table's Arabic column (H)
        $year = (int) CarbonImmutable::parse($p['period_end'])->format('Y');
        $release = $completion = [];
        $office = ['firm_name' => '', 'firm_title' => '', 'license' => '', 'address' => '', 'city' => '', 'partners' => []];
        try {
            if ($report->company) {
                $plan = AuditPlan::of($report->company, $year);
                $release = (array) ($plan->release ?? []);
                $completion = (array) ($plan->completion ?? []);
                $office = $report->company->office?->documentProfile() ?? $office;
            }
        } catch (Throwable) {
        }
        $partner = $office['partners'][min(max(0, (int) ($release['partner'] ?? 0)), max(0, count($office['partners']) - 1))] ?? ['name' => '', 'license' => ''];
        $opinion = in_array($release['opinion'] ?? null, array_keys($this->cfg['opinions']), true) ? $release['opinion'] : 'unmodified';
        $opinionText = $this->cfg['opinions'][$opinion];
        $date = trim((string) ($release['report_date'] ?? ''));
        $yes = $this->cfg['yes'];
        $no = $this->cfg['no'];
        $values = [
            'NameOfAuditFirm' => trim($office['firm_name'].' '.$office['firm_title']),
            'RegistrationNumberOfAuditFirm' => $office['license'],
            'AddressOfAuditFirm' => trim($office['address'].($office['city'] !== '' && ! str_contains($office['address'], $office['city']) ? ' - '.$office['city'] : ''), ' -'),
            'NameOfPartnerSigningOffAuditorsReport' => $partner['name'],
            'RegistrationNumberOfPartnerSigningOffAuditorsReport' => $partner['license'],
            'DisclosuresOfAuditorsReportExplanatory' => $yes,
            'NatureOfAuditorsOpinion' => $opinionText,
            'DetailsOfOpinionParagraphTextBlock' => $yes,
            'DetailsOfQualificationsParagraphTextBlock' => $yes,
            'MaterialUncertaintyRelatedToGoingConcern' => $opinion !== 'disclaimer' && (($completion['going_concern'] ?? null) === 'uncertainty_disclosed' || trim((string) ($release['gc_text'] ?? '')) !== '') ? $yes : $no,
            'DetailsOfEmphasisOfMatterTextBlock' => trim((string) ($release['emphasis'] ?? '')) !== '' ? $yes : $no,
            'KeyAuditMatters' => $no,
            'OtherMatters' => trim((string) ($release['other_matter'] ?? '')) !== '' ? $yes : $no,
            'ResponsibilitiesOfManagementAndThoseChargedWithGovernanceForFinancialStatements' => $yes,
            'AuditorsResponsibilitiesForAuditOfFinancialStatements' => $yes,
            'ReportOnOtherLegalAndRegulatoryRequirements' => $yes,
            'DateOfSigningAuditorsReport' => $date !== '' ? self::tryDate($date) : '',
        ];
        foreach ($values as $element => $v) {
            if (($row = $this->row($name, $element)) !== null) {
                $this->book->set($name, $col.$row, $v === '' ? null : $v);
            }
        }
        if ($values['NameOfPartnerSigningOffAuditorsReport'] === '' || $values['RegistrationNumberOfAuditFirm'] === '') {
            $this->check('warning', 'office', 'بيانات المكتب ناقصة (رقم الترخيص أو الشريك الموقّع). أكملها من ملف المكتب، أو اكتبها في iFile.', null);
        }
        if ($date === '') {
            $this->check('warning', 'report_date', 'تاريخ تقرير المراجع غير محدد في خطوة الإصدار، فتُرك فارغًا في ملف قوائم.', null);
        }
        if (! in_array($opinionText, $this->cfg['known_answers'], true)) {
            $this->check('info', 'opinion', "نوع الرأي كُتب «{$opinionText}». تأكد أنه نفس اختيار القائمة في iFile.", null);
        }
        $this->check('info', 'licence_dates', 'تاريخ ترخيص المكتب وتاريخ ترخيص الشريك لا يحفظهما البرنامج: اكتبهما في iFile.', null);
    }

    /** A row of a sheet by its element (the filing and report sheets, not indexed). */
    private function row(string $sheet, string $element): ?int
    {
        $col = $this->cfg['columns']['element'];
        foreach ($this->book->cells($sheet) as $coord => [$value]) {
            if (is_string($value) && preg_match('/^'.$col.'(\d+)$/', $coord, $m) && preg_match('/#mci-[a-z]+_'.preg_quote($element, '/').'(@|$)/', $value)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    private static function tryDate(string $d): string
    {
        try {
            return CarbonImmutable::parse(str_replace('/', '-', $d))->format('d/M/Y');
        } catch (Throwable) {
            return $d;
        }
    }

    /* ---------- helpers ---------- */

    private function elementLabel(string $sheet, string $element): string
    {
        $row = $this->cell($sheet, $element, 0);
        $v = $row !== null ? $this->book->value($this->sheet($sheet), $this->cfg['columns']['label'].$row) : null;

        return is_string($v) ? trim($v) : $element;
    }

    private function line(string $key, array $r, ?float $cur, ?float $cmp, ?string $sheet, ?string $element, array $options, bool $chosen = false, bool $review = false): array
    {
        return [
            'key' => $key, 'label_ar' => $this->label($r), 'statement' => $r['statement'], 'current' => $cur, 'comparative' => $cmp,
            'sheet' => $sheet, 'element' => $element, 'element_label' => $sheet && $element ? $this->elementLabel($sheet, $element) : null,
            'options' => $sheet ? array_map(fn ($e) => ['element' => $e, 'label_ar' => $this->elementLabel($sheet, $e)], array_values(array_unique($options))) : [],
            'chosen' => $chosen, 'review' => $review,
        ];
    }

    private function label(array $r): string
    {
        return trim((string) ($r['label_ar'] ?? $r['key'] ?? ''));
    }

    private function check(string $level, string $code, string $message, ?string $key): void
    {
        $this->checks[] = ['level' => $level, 'code' => $code, 'message_ar' => $message, 'line_key' => $key];
    }

    /** A row's figure of a year, as the statements show it (whole riyals); null when missing. */
    public static function amount(array $r, string $year): ?float
    {
        if (isset($r['shown'][$year]) && is_numeric($r['shown'][$year])) {
            return (float) $r['shown'][$year];
        }
        $f = $r[$year] ?? null;
        $a = is_array($f) ? ($f['amount'] ?? null) : (is_numeric($f) ? $f : null);

        return $a === null ? null : (float) round((float) $a);
    }

    private static function cellAmount(array $r, string $col): ?float
    {
        if (isset($r['shown'][$col]) && is_numeric($r['shown'][$col])) {
            return (float) $r['shown'][$col];
        }
        $f = $r['cells'][$col] ?? null;
        $a = is_array($f) ? ($f['amount'] ?? null) : (is_numeric($f) ? $f : null);

        return $a === null ? null : (float) round((float) $a);
    }
}
