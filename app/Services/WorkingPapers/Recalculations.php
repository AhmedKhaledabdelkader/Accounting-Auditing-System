<?php

namespace App\Services\WorkingPapers;

use DateTimeImmutable;
use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The recalculation papers: end-of-service benefits, depreciation, prepaid expenses, the receivables allowance, and the
 * payroll matched with payments and the bank (config/recalculations.php). The client fills what only the client has; the
 * paper's own formulas show the result in Excel, and `analyse()` recalculates the same in PHP from the filled cells, row by
 * row, and compares with the books: a difference per row, a total against the trial balance, and what is not filled.
 *
 * Layout of every paper: title (A1), the entity (D3), the date of the calculation (D4: the period end), the total per the
 * books / trial balance (D5), headers in row 7, one row per employee, asset, contract, customer. A column is `in` (typed by the
 * client) or `calc` (a formula, given as an Excel template where `{key}` is that column's letter and `{r}` the row).
 */
final class Recalculations
{
    public const FIRST_ROW = 8;
    public const ROWS = 60;

    /** @return array<string, list<array{0: string, 1: string, 2: string, 3?: string}>> key → columns [key, label, type: text|date|num|choice|calc, formula] */
    private static function columns(): array
    {
        $bands = config('recalculations.ecl.bands');

        return [
            'eosb' => [
                ['name', 'الموظف', 'text'], ['start', 'بداية التعاقد', 'date'], ['end', 'نهاية الخدمة (فارغة = تاريخ الاحتساب)', 'date'],
                ['basic', 'الأساسي', 'num'], ['housing', 'بدل السكن', 'num'], ['transport', 'بدل الانتقال', 'num'], ['other', 'بدلات أخرى', 'num'],
                ['reason', 'سبب انتهاء الخدمة (إنهاء / استقالة)', 'choice'],
                ['years', 'سنوات الخدمة', 'calc', '=IF({start}{r}="","",(IF({end}{r}="",$D$4,{end}{r})-{start}{r})/365)'],
                ['entitlement', 'المستحق (إعادة الاحتساب)', 'calc', '=IF({start}{r}="","",ROUND(IF({years}{r}<5,{years}{r}*0.5,2.5+MAX(0,{years}{r}-'.(1826 / 365).'))*({basic}{r}+{housing}{r}+{transport}{r}+{other}{r})*IF(OR({reason}{r}="",{reason}{r}="إنهاء"),1,IF({years}{r}<2,0,IF({years}{r}<5,1/3,IF({years}{r}<10,2/3,1)))),2))'],
                ['book', 'المخصص حسب الدفاتر', 'num'],
                ['diff', 'الفرق', 'calc', '=IF({start}{r}="","",{entitlement}{r}-{book}{r})'],
            ],
            'depreciation' => [
                ['name', 'اسم الأصل', 'text'], ['category', 'البند / الفئة', 'text'], ['cost', 'تكلفة الشراء', 'num'], ['additions', 'الإضافات', 'num'], ['disposals', 'الاستبعادات', 'num'],
                ['bought', 'تاريخ الشراء', 'date'], ['rate', 'نسبة الإهلاك (مثال 10%)', 'num'], ['opening', 'مجمع الإهلاك أول المدة', 'num'], ['disposal_dep', 'مجمع إهلاك الاستبعادات', 'num'],
                ['total', 'إجمالي قيمة الأصل', 'calc', '=IF({name}{r}="","",{cost}{r}+{additions}{r}-{disposals}{r})'],
                ['charge', 'إهلاك العام', 'calc', '=IF({name}{r}="","",MAX(0,MIN({total}{r},{total}{r}*IF({rate}{r}>1,{rate}{r}/100,{rate}{r})*($D$4-{bought}{r})/365)-{opening}{r}))'],
                ['closing', 'مجمع الإهلاك آخر المدة', 'calc', '=IF({name}{r}="","",{opening}{r}+{charge}{r}-{disposal_dep}{r})'],
                ['nbv', 'الصافي (إعادة الاحتساب)', 'calc', '=IF({name}{r}="","",{total}{r}-{closing}{r})'],
                ['book', 'الصافي حسب الدفاتر', 'num'],
                ['diff', 'الفرق', 'calc', '=IF({name}{r}="","",{nbv}{r}-{book}{r})'],
            ],
            'prepaid' => [
                ['name', 'البند (عقد إيجار، تأمين...)', 'text'], ['start', 'بداية العقد', 'date'], ['end', 'نهاية العقد', 'date'], ['value', 'قيمة العقد بعد التعديل', 'num'],
                ['opening', 'المدفوع مقدماً من العام السابق', 'num'], ['payments', 'الدفعات خلال العام', 'num'],
                ['days', 'أيام العقد', 'calc', '=IF({name}{r}="","",{end}{r}-{start}{r}+1)'],
                ['remaining', 'الأيام المتبقية بعد تاريخ الاحتساب', 'calc', '=IF({name}{r}="","",MAX(0,{end}{r}-$D$4))'],
                ['closing', 'المدفوع مقدماً آخر المدة (إعادة الاحتساب)', 'calc', '=IF({name}{r}="","",ROUND({value}{r}*{remaining}{r}/{days}{r},2))'],
                ['expense', 'المصروف المحمّل على العام', 'calc', '=IF({name}{r}="","",{opening}{r}+{payments}{r}-{closing}{r})'],
                ['book', 'المدفوع مقدماً حسب الدفاتر', 'num'],
                ['diff', 'الفرق', 'calc', '=IF({name}{r}="","",{closing}{r}-{book}{r})'],
            ],
            'ecl' => [
                ['name', 'العميل', 'text'], ['balance', 'الرصيد', 'num'],
                ...array_map(fn ($k, $b) => [$k, $b[0], 'num'], array_keys($bands), $bands),
                ['specific', 'مخصص محدد للعميل (إن وجد)', 'num'],
                ['allowance', 'المخصص (إعادة الاحتساب)', 'calc', '=IF({name}{r}="","",ROUND({current}{r}*{current}$6+{d90}{r}*{d90}$6+{d180}{r}*{d180}$6+{d365}{r}*{d365}$6+{over}{r}*{over}$6+{specific}{r},2))'],
                ['book', 'المخصص حسب الدفاتر', 'num'],
                ['diff', 'الفرق', 'calc', '=IF({name}{r}="","",{allowance}{r}-{book}{r})'],
            ],
            // The balance rolled forward (or the bank's own, when the year's repayments aren't given), the year's finance cost on the
            // average balance for the days it was owed, the profit accrued since it was last paid, and what falls due within 12 months.
            'loans' => [
                ['name', 'القرض / جهة التمويل (ورقم العقد)', 'text'], ['start', 'تاريخ بدء القرض', 'date'], ['end', 'تاريخ آخر قسط', 'date'],
                ['repayment', 'السداد (أقساط / دفعة واحدة)', 'choice'], ['rate', 'معدل الربح السنوي (مثال 5%)', 'num'],
                ['opening', 'رصيد الأصل أول المدة', 'num'], ['drawn', 'المسحوب خلال العام', 'num'], ['repaid', 'المسدد من الأصل خلال العام', 'num'],
                ['last_paid', 'تاريخ آخر سداد للربح حتى نهاية الفترة', 'date'], ['confirmed', 'رصيد الأصل حسب الجدول أو مصادقة البنك', 'num'],
                ['after12', 'رصيد الأصل حسب الجدول بعد 12 شهرًا', 'num'],
                ['closing', 'رصيد الأصل آخر المدة (إعادة الاحتساب)', 'calc', '=IF({name}{r}="","",IF(AND({confirmed}{r}<>"",OR({repaid}{r}="",AND({opening}{r}="",{drawn}{r}=""))),{confirmed}{r},{opening}{r}+{drawn}{r}-{repaid}{r}))'],
                ['finance', 'تكلفة التمويل للعام (تقديرية)', 'calc', '=IF(OR({name}{r}="",{rate}{r}="",AND({opening}{r}="",{drawn}{r}="")),"",ROUND(({opening}{r}+{drawn}{r}+{closing}{r})/2*IF({rate}{r}>=1,{rate}{r}/100,{rate}{r})*MAX(0,IF({end}{r}="",$D$4,MIN($D$4,{end}{r}))-MAX(EDATE($D$4,-12),{start}{r}))/365,2))'],
                ['accrued', 'الربح المستحق غير المدفوع', 'calc', '=IF(OR({name}{r}="",{rate}{r}="",{last_paid}{r}=""),"",ROUND({closing}{r}*IF({rate}{r}>=1,{rate}{r}/100,{rate}{r})*MAX(0,$D$4-{last_paid}{r})/365,2))'],
                ['current', 'الجزء المتداول (خلال 12 شهرًا)', 'calc', '=IF({name}{r}="","",IF({after12}{r}<>"",MAX(0,{closing}{r}-{after12}{r}),IF({end}{r}="",IF({closing}{r}=0,0,""),IF({end}{r}-$D$4<=366,{closing}{r},IF({repayment}{r}="دفعة واحدة",0,ROUND({closing}{r}*365/({end}{r}-$D$4),2))))))'],
                ['non_current', 'الجزء غير المتداول', 'calc', '=IF(OR({name}{r}="",{current}{r}=""),"",{closing}{r}-{current}{r})'],
                ['book', 'الرصيد حسب الدفاتر', 'num'],
                ['diff', 'الفرق', 'calc', '=IF(OR({name}{r}="",{book}{r}=""),"",{closing}{r}-{book}{r})'],
            ],
            'payroll' => [
                ['name', 'الموظف', 'text'], ['payroll', 'صافي الراتب حسب كشف الرواتب', 'num'], ['paid', 'المسدد حسب ملف السداد', 'num'], ['bank', 'المخصوم حسب كشف حساب البنك', 'num'],
                ['diff_paid', 'فرق الكشف عن السداد', 'calc', '=IF({name}{r}="","",{payroll}{r}-{paid}{r})'],
                ['diff_bank', 'فرق السداد عن البنك', 'calc', '=IF({name}{r}="","",{paid}{r}-{bank}{r})'],
            ],
        ];
    }

    /** @return list<array{0: string, 1: string, 2: string}> the columns the paper is filled in (not the ones it calculates), with the letter of each */
    public static function inputColumns(string $key): array
    {
        $out = [];
        foreach (self::columns()[$key] as $i => $c) {
            $c[2] !== 'calc' && $out[] = [$c[0], $c[1], $c[2], Coordinate::stringFromColumnIndex($i + 1)];
        }

        return $out;
    }

    /**
     * The rows read, put the way the paper's formulas take them (2026-12-21, the demo's full cycle): a depreciation rate
     * written as a percentage (10 for 10%) as its fraction, else the year's charge was the whole cost; an asset bought within
     * the period has its cost as the year's addition, once (the register's cost and the invoices' addition of one asset, read
     * from two files, are the same money). An asset gone within the period (its disposals the whole of its cost) has nothing charged on
     * it by the paper, so what is removed with it is its opening accumulated depreciation: its net book value nil, whatever the
     * register's accumulated depreciation to the date of the sale.
     *
     * @param list<array<string, mixed>> $rows
     */
    public static function tidy(string $key, array $rows, string $periodStart): array
    {
        if ($key === 'loans') {
            foreach ($rows as &$r) {
                if (is_numeric($r['rate'] ?? null) && (float) $r['rate'] >= 1) {
                    $r['rate'] = round((float) $r['rate'] / 100, 6);
                }
            }

            return $rows;
        }
        if ($key !== 'depreciation') {
            return $rows;
        }
        foreach ($rows as &$r) {
            if (is_numeric($r['rate'] ?? null) && (float) $r['rate'] > 1) {
                $r['rate'] = round((float) $r['rate'] / 100, 6);
            }
            $bought = is_string($r['bought'] ?? null) ? substr($r['bought'], 0, 10) : null;
            if ($bought !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bought) && $bought >= $periodStart && is_numeric($r['cost'] ?? null) && (float) $r['cost'] > 0) {
                $added = is_numeric($r['additions'] ?? null) ? (float) $r['additions'] : 0.0;
                if ($added == 0.0) {
                    $r['additions'] = (float) $r['cost'];
                }
                if ($added == 0.0 || abs($added - (float) $r['cost']) < 0.01) {
                    $r['cost'] = null;
                }
            }
            $total = (float) ($r['cost'] ?? 0) + (float) ($r['additions'] ?? 0);
            if ($total > 0 && is_numeric($r['disposals'] ?? null) && (float) $r['disposals'] >= $total - 0.01) {
                $r['disposal_dep'] = (float) ($r['opening'] ?? 0);
            }
        }

        return $rows;
    }

    public static function has(string $key): bool
    {
        return isset(self::columns()[$key]);
    }

    /** The blank paper, made once for the definition as it is now and kept (making one is slow, a client takes five). */
    public function cachedTemplate(string $key): string
    {
        $version = md5(filemtime(__FILE__).'|'.filemtime(config_path('recalculations.php')).'|'.app()->getLocale());
        $file = storage_path("framework/cache/recalc-templates/{$key}-{$version}.xlsx");
        if (! is_file($file)) {
            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, $this->template($key));
        }

        return (string) file_get_contents($file);
    }

    /** The blank paper (xlsx bytes) for a recalculation. */
    public function template(string $key): string
    {
        $cols = self::columns()[$key];
        $letters = [];
        foreach ($cols as $i => $c) {
            $letters[$c[0]] = Coordinate::stringFromColumnIndex($i + 1);
        }
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle(mb_substr((string) config("recalculations.papers.{$key}"), 0, 31));
        $sheet->setRightToLeft(true);
        $sheet->setCellValue('A1', (string) config("recalculations.papers.{$key}"));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->setCellValue('A2', __("portal.recalc.purpose.{$key}", [], 'ar'));
        $yellow = fn (string $range) => $sheet->getStyle($range)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FFF2CC');
        foreach ([[3, 'اسم المنشأة'], [4, 'تاريخ الاحتساب (نهاية الفترة)'], [5, 'الإجمالي حسب ميزان المراجعة / الدفاتر']] as [$r, $label]) {
            $sheet->setCellValue("A{$r}", $label);
            $yellow("D{$r}");
        }
        $sheet->getStyle('D4')->getNumberFormat()->setFormatCode('yyyy-mm-dd');
        $sheet->getStyle('D5')->getNumberFormat()->setFormatCode('#,##0.00');
        if ($key === 'ecl') {
            $sheet->setCellValue('A6', 'نسبة المخصص لكل فئة عمرية (عدّلها عند الحاجة)');
            foreach (config('recalculations.ecl.bands') as $k => $b) {
                $sheet->setCellValue($letters[$k].'6', $b[1]);
                $sheet->getStyle($letters[$k].'6')->getNumberFormat()->setFormatCode('0.0%');
                $yellow($letters[$k].'6');
            }
        }
        foreach ($cols as $i => [$k, $label, $type]) {
            $col = $letters[$k];
            $sheet->setCellValue($col.'7', $label);
            $sheet->getColumnDimension($col)->setWidth(18);
            for ($r = self::FIRST_ROW; $r < self::FIRST_ROW + self::ROWS; $r++) {
                $cell = $sheet->getCell($col.$r);
                if ($type === 'calc') {
                    $formula = $cols[$i][3];
                    $cell->setValue(preg_replace_callback('/\{(\w+)\}/', fn ($m) => $m[1] === 'r' ? (string) $r : $letters[$m[1]], $formula));
                    $cell->getStyle()->getNumberFormat()->setFormatCode('#,##0.00');
                    continue;
                }
                $yellow($col.$r);
                $cell->getStyle()->getFont()->getColor()->setRGB('0000FF');
                $format = match ($type) {
                    'date' => 'yyyy-mm-dd', 'num' => '#,##0.00', default => null,
                };
                if ($format) {
                    $cell->getStyle()->getNumberFormat()->setFormatCode($format);
                }
            }
            if ($type === 'choice') {
                $v = $sheet->getCell($col.self::FIRST_ROW)->getDataValidation();
                $v->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST)->setFormula1($k === 'repayment' ? '"أقساط,دفعة واحدة"' : '"إنهاء,استقالة"')->setShowDropDown(true);
                $sheet->setDataValidation($col.self::FIRST_ROW.':'.$col.(self::FIRST_ROW + self::ROWS - 1), $v);
            }
        }
        $last = Coordinate::stringFromColumnIndex(count($cols));
        $head = $sheet->getStyle("A7:{$last}7");
        $head->getFont()->setBold(true);
        $head->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('D9D9D9');
        $head->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(7)->setRowHeight(45);
        $sheet->freezePane('B8');
        $total = self::FIRST_ROW + self::ROWS;
        $sheet->setCellValue("A{$total}", 'الإجمالي');
        foreach ($cols as [$k, , $type]) {
            if ($type === 'num' || $type === 'calc') {
                $col = $letters[$k];
                if (! in_array($k, ['rate', 'years', 'days', 'remaining'], true)) {
                    $sheet->setCellValue($col.$total, "=SUM({$col}".self::FIRST_ROW.":{$col}".($total - 1).')');
                    $sheet->getStyle($col.$total)->getNumberFormat()->setFormatCode('#,##0.00');
                }
            }
        }
        $sheet->getStyle("A{$total}:{$last}{$total}")->getFont()->setBold(true);

        $writer = new Xlsx($book);
        $path = tempnam(sys_get_temp_dir(), 'rc');
        $writer->save($path);
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /**
     * Recalculates a filled paper.
     *
     * @return array{kind: string, key: string, rows_used: int, computed: float, book: float, difference: float, trial_balance: ?float, tb_difference: ?float,
     *               differing: list<array{row: int, name: string, computed: float, book: float, difference: float}>, missing: list<string>, lines: list<string>}
     */
    public function analyse(string $key, string $path): array
    {
        $cols = self::columns()[$key];
        $sheet = IOFactory::load($path)->getSheet(0);
        $at = self::date($sheet->getCell('D4')->getValue());
        $tb = is_numeric($v = $sheet->getCell('D5')->getValue()) ? (float) $v : null;
        $letters = [];
        foreach ($cols as $i => $c) {
            $letters[$c[0]] = Coordinate::stringFromColumnIndex($i + 1);
        }
        $rates = [];
        if ($key === 'ecl') {
            foreach (config('recalculations.ecl.bands') as $k => $b) {
                $rates[$k] = is_numeric($r = $sheet->getCell($letters[$k].'6')->getValue()) ? (float) $r : $b[1];
            }
        }
        $missing = [];
        trim((string) $sheet->getCell('D3')->getValue()) === '' && $missing[] = 'اسم المنشأة';
        $at === null && $missing[] = 'تاريخ الاحتساب';

        $used = 0;
        $computed = 0.0;
        $book = 0.0;
        $differing = [];
        $loans = [];
        $booked = false;
        $tolerance = (float) config('recalculations.tolerance', 1.0);
        for ($r = self::FIRST_ROW; $r < self::FIRST_ROW + self::ROWS; $r++) {
            $row = ['blank' => []];
            foreach ($cols as [$k, , $type]) {
                if ($type !== 'calc') {
                    $raw = $sheet->getCell($letters[$k].$r)->getValue();
                    trim((string) $raw) === '' && $row['blank'][] = $k;
                    $row[$k] = match ($type) {
                        'date' => self::date($raw), 'num' => is_numeric($raw) ? (float) $raw : 0.0, default => trim((string) $raw),
                    };
                }
            }
            if ($row['name'] === '') {
                continue;
            }
            $used++;
            if ($at === null) {
                continue;
            }
            [$value, $inBooks, $why] = $this->figures($key, $row, $at, $rates);
            if ($why !== null) {
                $missing[] = "{$row['name']}: {$why}";
                continue;
            }
            $computed += $value;
            $book += $inBooks;
            if ($key === 'payroll' && abs($row['paid'] - $row['bank']) > $tolerance) {   // the payment against the bank statement
                $differing[] = ['row' => $r - self::FIRST_ROW + 1, 'name' => $row['name'].' ('.__('portal.recalc.paid_vs_bank').')', 'computed' => round($row['paid'], 2), 'book' => round($row['bank'], 2), 'difference' => round($row['paid'] - $row['bank'], 2)];
            }
            if ($key === 'ecl' && abs(array_sum(array_intersect_key($row, $rates)) - $row['balance']) > $tolerance) {
                $missing[] = "{$row['name']}: ".__('portal.recalc.bands_differ');
            }
            if ($key === 'loans') {
                $loans[] = $loan = self::loan($row, $at);
                foreach ($loan['gaps'] as $gap) {
                    $missing[] = "{$row['name']}: {$gap}";
                }
                if (! in_array('confirmed', $row['blank'], true) && abs($loan['closing'] - $row['confirmed']) > $tolerance) {   // against the bank's own balance
                    $differing[] = ['row' => $r - self::FIRST_ROW + 1, 'name' => $row['name'].' ('.__('portal.recalc.loan_vs_bank').')', 'computed' => $loan['closing'], 'book' => round($row['confirmed'], 2), 'difference' => round($loan['closing'] - $row['confirmed'], 2)];
                }
                if (in_array('book', $row['blank'], true)) {
                    continue;   // the books' balance of this loan isn't known: the total is compared with the trial balance
                }
                $booked = true;
            }
            if (abs($value - $inBooks) > $tolerance) {
                $differing[] = ['row' => $r - self::FIRST_ROW + 1, 'name' => $row['name'], 'computed' => round($value, 2), 'book' => round($inBooks, 2), 'difference' => round($value - $inBooks, 2)];
            }
        }
        if ($key === 'loans' && ! $booked && $tb !== null) {
            $book = $tb;   // no loan has its own balance in the books: the trial balance's total is theirs
        }
        usort($differing, fn ($a, $b) => abs($b['difference']) <=> abs($a['difference']));

        $result = $this->result($key, $used, round($computed, 2), round($book, 2), $tb, $differing, $missing);

        return $key === 'loans' ? self::withLoans($result, $loans) : $result;
    }

    /**
     * One loan at the date: its principal, the year's finance cost (the average balance × the rate × the days owed ÷ 365), the
     * profit accrued since it was last paid, and its parts due within 12 months and after. The schedule's own balance 12 months on gives the
     * parts when it is known; else the instalments are taken as equal over the time left (a single payment: by its date). Null: what it
     * needs isn't there, said in `gaps`. The same rules as the paper's formulas.
     *
     * @return array{closing: float, finance: ?float, accrued: ?float, current: ?float, non_current: ?float, gaps: list<string>}
     */
    public static function loan(array $row, DateTimeInterface $at): array
    {
        $blank = fn (string $k) => in_array($k, $row['blank'] ?? [], true);
        $days = fn (DateTimeInterface $from, DateTimeInterface $to) => (int) round(($to->getTimestamp() - $from->getTimestamp()) / 86400);
        $gaps = [];
        $unopened = $blank('opening') && $blank('drawn');
        $closing = round(! $blank('confirmed') && ($blank('repaid') || $unopened) ? $row['confirmed'] : $row['opening'] + $row['drawn'] - $row['repaid'], 2);
        $rate = $row['rate'] >= 1 ? $row['rate'] / 100 : $row['rate'];

        $finance = $accrued = null;
        if ($blank('rate')) {
            $gaps[] = 'معدل الربح ناقص (لم تُحتسب تكلفة التمويل)';
        } else {
            if ($unopened) {
                $gaps[] = 'رصيد أول المدة ناقص (لم تُحتسب تكلفة التمويل)';
            } else {
                $yearAgo = DateTimeImmutable::createFromInterface($at)->modify('-1 year');
                $from = $row['start'] !== null && $row['start'] > $yearAgo ? $row['start'] : $yearAgo;
                $to = $row['end'] !== null && $row['end'] < $at ? $row['end'] : $at;
                $finance = round(($row['opening'] + $row['drawn'] + $closing) / 2 * $rate * max(0, $days($from, $to)) / 365, 2);
            }
            if ($row['last_paid'] !== null) {
                $accrued = round($closing * $rate * max(0, $days($row['last_paid'], $at)) / 365, 2);
            } elseif (abs($closing) < 0.005) {
                $accrued = 0.0;
            } else {
                $gaps[] = 'تاريخ آخر سداد للربح ناقص (لم يُحتسب الربح المستحق)';
            }
        }

        $left = $row['end'] === null ? null : $days($at, $row['end']);
        $current = match (true) {
            ! $blank('after12') => round(max(0, $closing - $row['after12']), 2),
            abs($closing) < 0.005 => 0.0,
            $left === null => null,
            $left <= 366 => $closing,
            str_starts_with($row['repayment'], 'دفعة') => 0.0,
            default => round($closing * 365 / $left, 2),
        };
        $current === null && $gaps[] = 'تاريخ آخر قسط ناقص (لم يُحدَّد الجزء المتداول)';

        return ['closing' => $closing, 'finance' => $finance, 'accrued' => $accrued, 'current' => $current,
            'non_current' => $current === null ? null : round($closing - $current, 2), 'gaps' => $gaps];
    }

    /** The loans' totals on the result; a total one loan has no figure for is null, never short of it. */
    private static function withLoans(array $result, array $loans): array
    {
        $sum = fn (string $k) => $loans === [] || in_array(null, array_column($loans, $k), true) ? null : round(array_sum(array_column($loans, $k)), 2);
        $result['loans'] = ['finance_cost' => $sum('finance'), 'accrued' => $sum('accrued'), 'current' => $sum('current'), 'non_current' => $sum('non_current'),
            'finance_booked' => null, 'finance_difference' => null];
        foreach (['finance_cost', 'accrued', 'current', 'non_current'] as $k) {
            $result['loans'][$k] !== null && $result['lines'][] = __("portal.recalc.loans.{$k}", ['amount' => number_format($result['loans'][$k], 2)]);
        }

        return $result;
    }

    /** The year's finance cost against the interest the books charged (PaperMaker::financeBooked). */
    public static function withFinanceBooked(array $result, ?float $booked): array
    {
        $cost = $result['loans']['finance_cost'] ?? null;
        if ($booked === null || $cost === null) {
            return $result;
        }
        $result['loans']['finance_booked'] = $booked;
        $result['loans']['finance_difference'] = round($cost - $booked, 2);
        $result['lines'][] = __('portal.recalc.loans.finance_vs_books', ['booked' => number_format($booked, 2), 'difference' => number_format($cost - $booked, 2)]);

        return $result;
    }

    /**
     * One row's recalculated figure and the books' (the pair compared): for payroll, the payroll against the payments and,
     * in the second figure, the bank.
     *
     * @return array{0: float, 1: float, 2: ?string} [recalculated, per the books, why it can't be]
     */
    public function figures(string $key, array $row, DateTimeInterface $at, array $rates = []): array
    {
        $round = fn (float $v) => round($v, 2);
        switch ($key) {
            case 'eosb':
                if ($row['start'] === null) {
                    return [0.0, 0.0, 'بداية التعاقد ناقصة'];
                }
                $end = $row['end'] ?? $at;
                $years = max(0, ($end->getTimestamp() - $row['start']->getTimestamp()) / 86400) / 365;
                $gross = $row['basic'] + $row['housing'] + $row['transport'] + $row['other'];
                $five = (float) config('recalculations.eosb.five_years');
                $base = $years < 5 ? $years * 0.5 * $gross : 2.5 * $gross + max(0, $years - $five) * $gross;
                $share = 1.0;
                if (str_starts_with($row['reason'], 'استقال')) {
                    foreach (config('recalculations.eosb.resignation') as [$upTo, $s]) {
                        if ($years < $upTo) {
                            $share = $s;
                            break;
                        }
                    }
                }

                return [$round($base * $share), $row['book'], null];
            case 'depreciation':
                if ($row['bought'] === null) {
                    return [0.0, 0.0, 'تاريخ الشراء ناقص'];
                }
                $total = $row['cost'] + $row['additions'] - $row['disposals'];
                $days = max(0, ($at->getTimestamp() - $row['bought']->getTimestamp()) / 86400);
                $rate = $row['rate'] > 1 ? $row['rate'] / 100 : $row['rate'];
                $charge = max(0, min($total, $total * $rate * $days / 365) - $row['opening']);
                $nbv = $total - ($row['opening'] + $charge - $row['disposal_dep']);

                return [$round($nbv), $row['book'], null];
            case 'prepaid':
                if ($row['start'] === null || $row['end'] === null || $row['end'] < $row['start']) {
                    return [0.0, 0.0, 'تواريخ العقد ناقصة أو مقلوبة'];
                }
                $days = ($row['end']->getTimestamp() - $row['start']->getTimestamp()) / 86400 + 1;
                $remaining = max(0, ($row['end']->getTimestamp() - $at->getTimestamp()) / 86400);

                return [$round($row['value'] * $remaining / $days), $row['book'], null];
            case 'ecl':
                $allowance = $row['specific'];
                foreach ($rates as $band => $rate) {
                    $allowance += ($row[$band] ?? 0.0) * $rate;
                }

                return [$round($allowance), $row['book'], null];
            case 'loans':
                $in = fn (string $k) => ! in_array($k, $row['blank'] ?? [], true);
                if (! $in('opening') && ! $in('drawn') && ! $in('confirmed')) {
                    return [0.0, 0.0, 'لا يوجد رصيد للقرض'];
                }

                return [self::loan($row, $at)['closing'], $row['book'], null];
            default: // payroll: the payroll against the payment (the difference to the bank is in the lines)
                return [$round($row['payroll']), $round($row['paid']), null];
        }
    }

    private function result(string $key, int $used, float $computed, float $book, ?float $tb, array $differing, array $missing): array
    {
        $title = (string) config("recalculations.papers.{$key}");
        $lines = [__('portal.recalc.rows', ['used' => $used]), __('portal.recalc.totals', ['computed' => number_format($computed, 2), 'book' => number_format($book, 2), 'difference' => number_format($computed - $book, 2)])];
        $tbDifference = $tb === null ? null : round($book - $tb, 2);
        // The recalculation against the trial balance itself: the difference an adjusting entry would correct.
        $vsTb = $tb === null || $key === 'payroll' ? null : round($computed - $tb, 2);
        if ($vsTb !== null) {
            $lines[] = __('portal.recalc.vs_tb', ['computed' => number_format($computed, 2), 'tb' => number_format($tb, 2), 'difference' => number_format($vsTb, 2)]);
        }
        if ($tbDifference !== null && abs($tbDifference) > (float) config('recalculations.tolerance', 1.0)) {
            $lines[] = __('portal.recalc.tb', ['difference' => number_format($tbDifference, 2)]);
        }
        foreach (array_slice($differing, 0, 5) as $d) {
            $lines[] = __('portal.recalc.row', ['name' => $d['name'], 'computed' => number_format($d['computed'], 2), 'book' => number_format($d['book'], 2), 'difference' => number_format($d['difference'], 2)]);
        }
        count($differing) > 5 && $lines[] = __('portal.recalc.more', ['count' => count($differing) - 5]);
        $missing !== [] && $lines[] = __('portal.recalc.missing', ['items' => implode('، ', array_slice($missing, 0, 6))]);

        return ['kind' => 'recalc', 'key' => $key, 'title' => $title, 'rows_used' => $used, 'computed' => $computed, 'book' => $book, 'difference' => round($computed - $book, 2),
            'trial_balance' => $tb, 'tb_difference' => $tbDifference, 'computed_vs_tb' => $vsTb, 'differing' => $differing, 'missing' => $missing, 'lines' => $lines];
    }

    private static function date(mixed $raw): ?DateTimeImmutable
    {
        if (is_numeric($raw) && $raw > 20000) {
            return DateTimeImmutable::createFromMutable(Date::excelToDateTimeObject((float) $raw));
        }
        if (is_string($raw) && ($t = strtotime(trim($raw))) !== false && trim($raw) !== '') {
            return (new DateTimeImmutable())->setTimestamp($t);
        }

        return null;
    }
}
