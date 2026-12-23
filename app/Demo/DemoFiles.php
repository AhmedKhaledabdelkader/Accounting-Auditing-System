<?php

namespace App\Demo;

use App\Demo\DemoBook as B;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Writes the full-cycle example's files from DemoBook: what the client would hand the office (the trial balance, last
 * year's issued statements with the auditor's report, the commercial registration, the articles, the analyses and
 * schedules). Every document says it is a made-up example («نموذج افتراضي لأغراض التجربة»).
 */
final class DemoFiles
{
    public const MARK = 'نموذج افتراضي لأغراض تجربة النظام — لا يمثل منشأة حقيقية';

    public function __construct(private readonly string $dir)
    {
        is_dir($dir) || mkdir($dir, 0775, true);
    }

    /** @return array<string, string> key => path */
    public function all(): array
    {
        return [
            'trial_balance' => $this->trialBalance(),
            'prior_statements' => $this->priorStatements(),
            'registration' => $this->registration(),
            'articles' => $this->articles(),
            'customers' => $this->customers(),
            'suppliers' => $this->suppliers(),
            'ageing' => $this->ageing(),
            'employees' => $this->employees(),
            'register' => $this->register(),
            'prepaid' => $this->prepaid(),
            'payroll' => $this->payroll(),
            'sales' => $this->sales(),
            'ecl_policy' => $this->eclPolicy(),
        ];
    }

    // ---------------------------------------------------------------- spreadsheets

    private function xlsx(string $name, string $sheet, array $rows, array $widths = []): string
    {
        $book = new Spreadsheet();
        $ws = $book->getActiveSheet();
        $ws->setTitle(mb_substr($sheet, 0, 31));
        $ws->setRightToLeft(true);
        $ws->fromArray($rows, null, 'A1', true);
        foreach ($widths as $col => $w) {
            $ws->getColumnDimension($col)->setWidth($w);
        }
        $path = $this->dir.'/'.$name;
        (new Xlsx($book))->save($path);

        return $path;
    }

    public function trialBalance(): string
    {
        $rows = [[B::NAME_AR], ['ميزان المراجعة للسنة المنتهية في 31 ديسمبر 2025م'], [],
            ['رقم الحساب', 'اسم الحساب', 'الرصيد الافتتاحي', '', 'حركة الفترة', '', 'الرصيد الختامي', ''],
            ['', '', 'مدين', 'دائن', 'مدين', 'دائن', 'مدين', 'دائن']];
        $t = array_fill(0, 6, 0.0);
        foreach (B::trialBalance() as $r) {
            $v = [$r['od'], $r['oc'], $r['pd'], $r['pc'], $r['cd'], $r['cc']];
            foreach ($v as $i => $x) {
                $t[$i] += $x;
            }
            $rows[] = [$r['number'], $r['name'], ...$v];
        }
        $rows[] = ['', 'الإجمالي', ...array_map(fn ($x) => round($x, 2), $t)];

        return $this->xlsx('trial-balance-2025.xlsx', 'ميزان المراجعة', $rows, ['B' => 44, 'C' => 14, 'D' => 14, 'E' => 14, 'F' => 14, 'G' => 14, 'H' => 14]);
    }

    public function customers(): string
    {
        $rows = [[B::NAME_AR], ['تحليل أرصدة العملاء في 31 ديسمبر 2025م'], [], ['كود العميل', 'اسم العميل', 'مدين', 'دائن']];
        foreach (B::CUSTOMERS as $c) {
            $rows[] = [$c[0], $c[1], max($c[2], 0), max(-$c[2], 0)];
        }
        $rows[] = ['', 'الإجمالي', array_sum(array_map(fn ($c) => max($c[2], 0), B::CUSTOMERS)), array_sum(array_map(fn ($c) => max(-$c[2], 0), B::CUSTOMERS))];

        return $this->xlsx('customers-analysis-2025.xlsx', 'العملاء', $rows, ['B' => 36, 'C' => 14, 'D' => 14]);
    }

    public function suppliers(): string
    {
        $rows = [[B::NAME_AR], ['تحليل أرصدة الموردين في 31 ديسمبر 2025م'], [], ['كود المورد', 'اسم المورد', 'مدين', 'دائن']];
        foreach (B::SUPPLIERS as $s) {
            $rows[] = [$s[0], $s[1], max($s[2], 0), max(-$s[2], 0)];
        }
        $rows[] = ['', 'الإجمالي', array_sum(array_map(fn ($s) => max($s[2], 0), B::SUPPLIERS)), array_sum(array_map(fn ($s) => max(-$s[2], 0), B::SUPPLIERS))];

        return $this->xlsx('suppliers-analysis-2025.xlsx', 'الموردون', $rows, ['B' => 36, 'C' => 14, 'D' => 14]);
    }

    public function ageing(): string
    {
        $rows = [[B::NAME_AR], ['أعمار الذمم المدينة في 31 ديسمبر 2025م'], [],
            ['كود العميل', 'اسم العميل', 'من 0 إلى 90 يوماً', 'من 91 إلى 180 يوماً', 'من 181 إلى 365 يوماً', 'أكثر من سنة', 'الإجمالي']];
        $t = [0, 0, 0, 0];
        foreach (B::CUSTOMERS as $c) {
            if ($c[3] === null) {
                continue;
            }
            foreach ($c[3] as $i => $a) {
                $t[$i] += $a;
            }
            $rows[] = [$c[0], $c[1], ...$c[3], array_sum($c[3])];
        }
        $rows[] = ['', 'الإجمالي', ...$t, array_sum($t)];
        $rows[] = [];
        $rows[] = ['', 'سياسة الشركة: يكوّن المخصص بنسب الخسائر التاريخية: 0.5% و3% و15% و60% لكل شريحة عمرية على التوالي.'];

        return $this->xlsx('receivables-ageing-2025.xlsx', 'أعمار الديون', $rows, ['B' => 36, 'C' => 16, 'D' => 16, 'E' => 16, 'F' => 14, 'G' => 14]);
    }

    public function employees(): string
    {
        $rows = [[B::NAME_AR], ['بيانات الموظفين لاحتساب مكافأة نهاية الخدمة في 31 ديسمبر 2025م'], [],
            ['م', 'اسم الموظف', 'الجنسية', 'تاريخ التعيين', 'الراتب الأساسي', 'بدل السكن', 'بدلات أخرى', 'إجمالي الراتب الشهري', 'الإدارة']];
        foreach (B::EMPLOYEES as $i => $e) {
            $rows[] = [$i + 1, $e[0], $e[1], $e[2], $e[3], $e[4], $e[5], $e[3] + $e[4] + $e[5], $e[6] === 'admin' ? 'الإدارة' : 'المبيعات'];
        }
        $rows[] = [];
        $rows[] = ['', 'رصيد المخصص في الدفاتر في 31/12/2025', '', '', B::eosbBooked()];

        return $this->xlsx('eosb-employees-2025.xlsx', 'الموظفون', $rows, ['B' => 26, 'C' => 12, 'D' => 14, 'H' => 18]);
    }

    public function register(): string
    {
        $rows = [[B::NAME_AR], ['سجل الأصول الثابتة في 31 ديسمبر 2025م'], [],
            ['كود الأصل', 'البيان', 'الفئة', 'تاريخ الشراء', 'التكلفة', 'نسبة الإهلاك %', 'مجمع الإهلاك أول السنة', 'إهلاك السنة', 'مجمع الإهلاك آخر السنة', 'صافي القيمة الدفترية', 'تاريخ البيع', 'متحصلات البيع']];
        foreach (B::REGISTER as $item) {
            $before = 0.0;
            for ($y = (int) substr($item[3], 0, 4); $y < 2025; $y++) {
                $before += B::depreciationOf($item, $y);
            }
            $charge = B::depreciationOf($item, 2025);
            $sold = $item[6] !== null;
            $rows[] = [$item[0], $item[1], B::CATEGORIES[$item[2]]['name'], $item[3], $item[4], $item[5], $before, $charge,
                $sold ? 0 : $before + $charge, $sold ? 0 : $item[4] - $before - $charge, $item[6] ?? '', $item[7] ?? ''];
        }

        return $this->xlsx('fixed-assets-register-2025.xlsx', 'سجل الأصول', $rows, ['B' => 26, 'C' => 16, 'D' => 13, 'G' => 18, 'I' => 18, 'J' => 18]);
    }

    public function prepaid(): string
    {
        $rows = [[B::NAME_AR], ['بيان المصروفات المدفوعة مقدماً في 31 ديسمبر 2025م'], [],
            ['البيان', 'المبلغ المدفوع', 'تاريخ السداد', 'بداية الفترة', 'نهاية الفترة', 'الرصيد في الدفاتر 31/12/2025'],
            ['إيجار المعرض والمستودع (سنة)', 132000, '2025-07-01', '2025-07-01', '2026-06-30', 66000],
            ['وثيقة التأمين الطبي للموظفين (سنة)', 36000, '2025-05-01', '2025-05-01', '2026-04-30', 24000],
            ['الإجمالي', 168000, '', '', '', 90000]];

        return $this->xlsx('prepaid-expenses-2025.xlsx', 'المدفوع مقدماً', $rows, ['A' => 36, 'B' => 14, 'C' => 13, 'D' => 13, 'E' => 13, 'F' => 24]);
    }

    /**
     * The wage protection file (WPS) for the year, per employee: the gross by the payroll, the social insurance withheld
     * (Saudis: 9.75% of basic and housing), the net, what the file paid and what left the bank. They agree.
     */
    public function wageProtection(): string
    {
        $rows = [[B::NAME_AR], ['ملف سداد الرواتب (نظام حماية الأجور) — إجمالي سنة 2025م لكل موظف'], [],
            ['اسم الموظف', 'إجمالي الرواتب حسب الكشف', 'استقطاع التأمينات', 'صافي الراتب حسب كشف الرواتب', 'المسدد حسب ملف السداد', 'المخصوم حسب كشف حساب البنك']];
        foreach (B::EMPLOYEES as $e) {
            $months = (int) substr($e[2], 0, 4) === 2025 ? 13 - (int) substr($e[2], 5, 2) : 12;
            $gross = ($e[3] + $e[4] + $e[5]) * $months;
            $gosi = str_starts_with($e[1], 'سعودي') ? round(($e[3] + $e[4]) * 0.0975 * $months, 2) : 0.0;
            $net = round($gross - $gosi, 2);
            $rows[] = [$e[0], $gross, $gosi, $net, $net, $net];
        }

        return $this->xlsx('wps-2025.xlsx', 'حماية الأجور', $rows, ['A' => 28, 'B' => 18, 'C' => 16, 'D' => 22, 'E' => 20, 'F' => 22]);
    }

    public function payroll(): string
    {
        $rows = [[B::NAME_AR], ['كشوف الرواتب الشهرية لسنة 2025م'], [],
            ['الشهر', 'اسم الموظف', 'الإدارة', 'الراتب الأساسي', 'بدل السكن', 'بدلات أخرى', 'الإجمالي']];
        $total = 0.0;
        for ($m = 1; $m <= 12; $m++) {
            foreach (B::EMPLOYEES as $e) {
                if ((int) substr($e[2], 0, 4) === 2025 && (int) substr($e[2], 5, 2) > $m) {
                    continue;
                }
                $sum = $e[3] + $e[4] + $e[5];
                $total += $sum;
                $rows[] = [sprintf('2025-%02d', $m), $e[0], $e[6] === 'admin' ? 'الإدارة' : 'المبيعات', $e[3], $e[4], $e[5], $sum];
            }
        }
        $rows[] = ['', 'الإجمالي', '', '', '', '', $total];

        return $this->xlsx('payroll-2025.xlsx', 'الرواتب', $rows, ['B' => 26]);
    }

    /** The year's sales invoices (before VAT, 15%), adding up to the sales account. */
    public function sales(): string
    {
        $rows = [[B::NAME_AR], ['قائمة فواتير المبيعات لسنة 2025م'], [], ['رقم الفاتورة', 'التاريخ', 'العميل', 'المبلغ قبل الضريبة', 'ضريبة القيمة المضافة', 'الإجمالي']];
        mt_srand(20251231);
        $target = 4600000.0;
        $n = 240;
        $weights = [];
        for ($i = 0; $i < $n; $i++) {
            $weights[] = mt_rand(20, 200);
        }
        $sum = array_sum($weights);
        $left = $target;
        $customers = array_values(array_filter(B::CUSTOMERS, fn ($c) => $c[2] > 0));
        for ($i = 0; $i < $n; $i++) {
            $amount = $i === $n - 1 ? $left : round($target * $weights[$i] / $sum, 2);
            $left = round($left - $amount, 2);
            $day = (int) floor($i * 365 / $n);
            $date = (new \DateTimeImmutable('2025-01-01'))->modify("+{$day} days")->format('Y-m-d');
            $c = $customers[$i % count($customers)];
            $rows[] = [sprintf('INV-2025-%04d', $i + 1), $date, $c[1], $amount, round($amount * 0.15, 2), round($amount * 1.15, 2)];
        }

        return $this->xlsx('sales-listing-2025.xlsx', 'المبيعات', $rows, ['A' => 16, 'B' => 12, 'C' => 32, 'D' => 18, 'E' => 18, 'F' => 16]);
    }

    // ---------------------------------------------------------------- documents (PDF)

    /**
     * The year's general journal (Excel), agreeing with the trial balance's movements account by account: the year's own
     * entries (the additions, the zakat paid, the dividends on a Friday, the disposal, a fee accrued with no description, the
     * stock adjusted by the manager at the year end, the depreciation and the end-of-service charge), and the rest of each
     * account's movement as monthly entries of the accounting system. Several carry what a journal test looks for.
     */
    public function journal(): string
    {
        $tb = collect(B::trialBalance())->keyBy('number');
        $left = $tb->map(fn ($r) => ['d' => (float) $r['pd'], 'c' => (float) $r['pc']])->all();
        $p = B::ppe(2025);
        $dep = B::depreciation(2025);
        $eosb = (float) B::pl2025()['6102'];
        $accountant = 'سارة الشهري';
        $special = [
            ['2025-01-01', 'شراء أرفف المستودع ونقاط البيع', $accountant, 'يدوي', [['1601', 15000, 0], ['1603', 12000, 0], ['1102', 0, 27000]]],
            ['2025-03-28', 'توزيع أرباح على الشركاء بقرار الشركاء', 'أحمد العتيبي', 'يدوي', [['3201', B::DIVIDENDS_2025, 0], ['1102', 0, B::DIVIDENDS_2025]]],
            ['2025-04-30', 'سداد الزكاة وضريبة الدخل عن 2024', $accountant, 'يدوي', [['2201', 28000, 0], ['2202', 6000, 0], ['1102', 0, 34000]]],
            ['2025-06-30', 'بيع السيارة الصالون للإدارة', $accountant, 'يدوي', [['1612', round($p['vehicles']['disposal_acc'], 2), 0], ['1102', 15000, 0],
                ['1602', 0, $p['vehicles']['disposal_cost']], ['4202', 0, B::disposalGain(2025)]]],
            ['2025-11-15', '', $accountant, 'يدوي', [['6107', 25000, 0], ['2102', 0, 25000]]],
            ['2025-12-30', 'تسوية مخزون آخر المدة', 'أحمد العتيبي', 'يدوي', [['5101', 50000, 0], ['1301', 0, 50000]]],
            ['2025-12-31', 'قيد إهلاك السنة', $accountant, 'يدوي', [['6104', $dep, 0], ...array_map(fn ($cat) => [B::CATEGORIES[$cat]['acc'], 0, round($p[$cat]['depreciation'], 2)], array_keys(B::CATEGORIES))]],
            ['2025-12-31', 'تكوين مخصص مكافأة نهاية الخدمة', $accountant, 'يدوي', [['6102', $eosb, 0], ['2301', 0, $eosb]]],
        ];
        $entries = [];
        foreach ($special as [$date, $text, $user, $type, $lines]) {
            foreach ($lines as [$n, $d, $c]) {
                $left[$n]['d'] = round($left[$n]['d'] - $d, 2);
                $left[$n]['c'] = round($left[$n]['c'] - $c, 2);
            }
            $entries[] = [$date, $text, $user, $type, $lines];
        }
        // The rest: a monthly entry of the system; whole riyals each month, December takes what is left; a month's
        // difference (the riyals rounded) on the bank.
        $months = [];
        for ($m = 1; $m <= 11; $m++) {
            $lines = [];
            foreach ($left as $n => $v) {
                foreach (['d', 'c'] as $side) {
                    if (($part = round($v[$side] / 12)) > 0) {
                        $lines[] = [(string) $n, $side === 'd' ? $part : 0, $side === 'c' ? $part : 0];
                    }
                }
            }
            $diff = round(array_sum(array_column($lines, 1)) - array_sum(array_column($lines, 2)), 2);
            $diff != 0 && $lines[] = ['1102', $diff < 0 ? -$diff : 0, $diff > 0 ? $diff : 0];
            $months[$m] = $lines;
        }
        $used = [];
        foreach ($months as $lines) {
            foreach ($lines as [$n, $d, $c]) {
                $used[$n]['d'] = ($used[$n]['d'] ?? 0) + $d;
                $used[$n]['c'] = ($used[$n]['c'] ?? 0) + $c;
            }
        }
        $december = [];
        foreach ($left as $n => $v) {
            foreach (['d', 'c'] as $side) {
                if (($rest = round($v[$side] - ($used[$n][$side] ?? 0), 2)) != 0) {
                    $december[] = [(string) $n, $side === 'd' ? $rest : 0, $side === 'c' ? $rest : 0];
                }
            }
        }
        $months[12] = $december;
        foreach ($months as $m => $lines) {
            $entries[] = [sprintf('2025-%02d-15', $m), 'قيود الفترة المرحلة من النظام - شهر '.$m, 'النظام', 'آلي', $lines];
        }
        usort($entries, fn ($a, $b) => strcmp($a[0], $b[0]));
        $rows = [['رقم القيد', 'التاريخ', 'رقم الحساب', 'اسم الحساب', 'البيان', 'مدين', 'دائن', 'المستخدم', 'نوع القيد']];
        foreach ($entries as $i => [$date, $text, $user, $type, $lines]) {
            foreach ($lines as [$n, $d, $c]) {
                $rows[] = ['JV-'.str_pad((string) ($i + 1), 4, '0', STR_PAD_LEFT), $date, (string) $n, B::ACCOUNTS[$n], $text, $d ?: null, $c ?: null, $user, $type];
            }
        }

        return $this->xlsx('general-journal-2025.xlsx', 'دفتر اليومية', $rows, ['A' => 10, 'B' => 12, 'C' => 10, 'D' => 34, 'E' => 40, 'F' => 14, 'G' => 14, 'H' => 14, 'I' => 10]);
    }

    /** A document of the company's (or the office's): its title, sub-title and body, the demo mark on each page. */
    public function document(string $name, string $title, string $sub, string $body): string
    {
        return $this->pdf($name, self::css().self::head($title, $sub).$body, $title.' - '.B::NAME_AR);
    }

    /** The company's manager's signature and the company's stamp, at the foot of its documents. */
    public static function companySign(string $date = '15 يناير 2026م'): string
    {
        return '<br><table><tr><td><p>المدير: أحمد سالم العتيبي</p><p style="font-size:20pt;color:#1a3c8f;font-style:italic">أحمد العتيبي</p><p>التاريخ: '.$date.'</p></td><td style="text-align:center">'
            .'<div style="width:130pt;height:130pt;border:3pt double #8f1a1a;border-radius:65pt;color:#8f1a1a;text-align:center;padding-top:40pt;font-size:10pt;font-weight:bold">'.B::NAME_AR.'<br>س.ت '.B::CR.'<br>الرياض</div></td></tr></table>';
    }

    public static function amount(float $v): string
    {
        return self::money($v);
    }

    private function pdf(string $name, string $html, string $title): string
    {
        $temp = storage_path('framework/cache/mpdf');
        is_dir($temp) || @mkdir($temp, 0775, true);
        $pdf = new Mpdf(['mode' => 'utf-8', 'format' => 'A4', 'tempDir' => $temp, 'default_font' => 'xbriyaz', 'directionality' => 'rtl',
            'margin_top' => 18, 'margin_bottom' => 16, 'margin_left' => 16, 'margin_right' => 16, 'margin_footer' => 6]);
        $pdf->SetTitle($title);
        $pdf->SetHTMLFooter('<div style="text-align:center;font-size:8pt;color:#888">'.self::MARK.' — صفحة {PAGENO}</div>');
        $pdf->WriteHTML($html);
        $path = $this->dir.'/'.$name;
        file_put_contents($path, $pdf->Output('', Destination::STRING_RETURN));

        return $path;
    }

    private static function css(): string
    {
        return '<style>body{font-family:xbriyaz;font-size:11pt;line-height:1.5} h1{text-align:center;font-size:16pt;margin:0} h2{text-align:center;font-size:13pt;margin:2pt 0}
            h3{font-size:12pt;margin:10pt 0 4pt;text-decoration:underline} table{width:100%;border-collapse:collapse} td,th{padding:2pt 4pt;font-size:10.5pt}
            th{border-bottom:1px solid #000} .n{text-align:left;width:22%} .note{text-align:center;width:8%} .t td{border-top:1px solid #000;font-weight:bold}
            .tt td{border-top:1px solid #000;border-bottom:3px double #000;font-weight:bold} .h td{font-weight:bold;padding-top:6pt} .grid td,.grid th{border:1px solid #444}</style>';
    }

    private static function money(float $v): string
    {
        $v = round($v);
        if (abs($v) < 0.5) {
            return '-';
        }

        return $v < 0 ? '('.number_format(-$v).')' : number_format($v);
    }

    private static function head(string $title, string $sub): string
    {
        return '<h1>'.B::NAME_AR.'</h1><h2>(شركة ذات مسؤولية محدودة)</h2><h2>'.$title.'</h2><h2 style="font-size:10.5pt">'.$sub.'</h2><br>';
    }

    /** A statement table: rows of [label, note, 2024, 2023, class]. */
    private static function table(array $rows, array $years = ['2024م', '2023م']): string
    {
        $h = '<table><tr><th></th><th class="note">إيضاح</th><th class="n">31 ديسمبر '.$years[0].'</th><th class="n">31 ديسمبر '.$years[1].'</th></tr>'
            .'<tr><td></td><td></td><td class="n">ريال سعودي</td><td class="n">ريال سعودي</td></tr>';
        foreach ($rows as $r) {
            [$label, $note, $a, $b, $class] = $r + [null, null, null, null, ''];
            $h .= '<tr class="'.$class.'"><td>'.$label.'</td><td class="note">'.($note ?? '').'</td><td class="n">'.($a === null ? '' : self::money($a)).'</td><td class="n">'.($b === null ? '' : self::money($b)).'</td></tr>';
        }

        return $h.'</table>';
    }

    public function priorStatements(): string
    {
        [$s4, $s3] = [B::sofp(2024), B::sofp(2023)];
        [$i4, $i3] = [B::income(2024), B::income(2023)];
        [$c4, $c3] = [B::cashFlow(2024), B::cashFlow(2023)];
        $sum = fn (array $s, array $keys) => array_sum(array_map(fn ($k) => $s[$k], $keys));
        $nca = ['ppe'];
        $ca = ['inventory', 'receivables', 'prepayments', 'due_from_rp', 'cash'];
        $eq = ['capital', 'reserve', 'retained'];
        $ncl = ['eosb'];
        $cl = ['payables', 'accruals', 'contract_liabilities', 'due_to_rp', 'zakat', 'tax'];
        $page = '<pagebreak />';
        $css = self::css();

        $html = $css.'<div style="text-align:center;padding-top:200pt"><h1 style="font-size:22pt">'.B::NAME_AR.'</h1><h2>(شركة ذات مسؤولية محدودة)</h2><h2>'.B::CITY.' - المملكة العربية السعودية</h2><br><br>'
            .'<h2 style="font-size:15pt">القوائم المالية وتقرير المراجع المستقل</h2><h2 style="font-size:15pt">للسنة المالية المنتهية في 31 ديسمبر 2024م</h2></div>';

        $html .= $page.self::head('فهرس القوائم المالية', '').'<table class="grid"><tr><th>البيان</th><th>الصفحة</th></tr>'
            .'<tr><td>تقرير المراجع المستقل</td><td>1-2</td></tr><tr><td>قائمة المركز المالي</td><td>3</td></tr><tr><td>قائمة الدخل الشامل</td><td>4</td></tr>'
            .'<tr><td>قائمة التغيرات في حقوق الملكية</td><td>5</td></tr><tr><td>قائمة التدفقات النقدية</td><td>6</td></tr><tr><td>إيضاحات حول القوائم المالية</td><td>7-14</td></tr></table>';

        $html .= $page.'<h1>تقرير المراجع المستقل</h1><br><p>إلى السادة الشركاء المحترمين<br>'.B::NAME_AR.' (شركة ذات مسؤولية محدودة)<br>'.B::CITY.' - المملكة العربية السعودية</p>'
            .'<h3>الرأي</h3><p>لقد راجعنا القوائم المالية لشركة الواحة الافتراضية للتجارة (شركة ذات مسؤولية محدودة) ("الشركة")، والتي تشمل قائمة المركز المالي كما في 31 ديسمبر 2024م، وقائمة الدخل الشامل وقائمة التغيرات في حقوق الملكية وقائمة التدفقات النقدية للسنة المنتهية في ذلك التاريخ، والإيضاحات المرفقة مع القوائم المالية، بما في ذلك ملخص للسياسات المحاسبية الهامة.</p>'
            .'<p>وفي رأينا، فإن القوائم المالية المرفقة تعرض بعدل، من جميع الجوانب الجوهرية، المركز المالي للشركة كما في 31 ديسمبر 2024م، وأداءها المالي وتدفقاتها النقدية للسنة المنتهية في ذلك التاريخ وفقاً للمعيار الدولي للتقرير المالي للمنشآت الصغيرة والمتوسطة الحجم المعتمد في المملكة العربية السعودية، والمعايير والإصدارات الأخرى المعتمدة من الهيئة السعودية للمراجعين والمحاسبين.</p>'
            .'<h3>أساس الرأي</h3><p>لقد قمنا بالمراجعة وفقاً للمعايير الدولية للمراجعة المعتمدة في المملكة العربية السعودية. ومسؤولياتنا بموجب تلك المعايير موضحة في قسم "مسؤوليات المراجع عن مراجعة القوائم المالية" في تقريرنا. ونحن مستقلون عن الشركة وفقاً لقواعد سلوك وآداب المهنة المعتمدة في المملكة العربية السعودية ذات الصلة بمراجعتنا للقوائم المالية، وقد وفينا أيضاً بمسؤولياتنا المسلكية الأخرى وفقاً لتلك القواعد. ونعتقد أن أدلة المراجعة التي حصلنا عليها كافية ومناسبة لتوفير أساس لإبداء رأينا.</p>'
            .'<h3>مسؤوليات الإدارة والمكلفين بالحوكمة عن القوائم المالية</h3><p>إن الإدارة هي المسؤولة عن إعداد القوائم المالية وعرضها بشكل عادل وفقاً للمعيار الدولي للتقرير المالي للمنشآت الصغيرة والمتوسطة الحجم المعتمد في المملكة العربية السعودية وأحكام نظام الشركات وعقد تأسيس الشركة، وعن الرقابة الداخلية التي تراها الإدارة ضرورية لتمكينها من إعداد قوائم مالية خالية من التحريف الجوهري، سواءً بسبب غش أو خطأ.</p>'
            .$page.'<h3>مسؤوليات المراجع عن مراجعة القوائم المالية</h3><p>تتمثل أهدافنا في الحصول على تأكيد معقول عما إذا كانت القوائم المالية ككل خالية من التحريف الجوهري، سواءً بسبب غش أو خطأ، وإصدار تقرير المراجع الذي يتضمن رأينا. ويُعد التأكيد المعقول مستوى عالٍ من التأكيد، إلا أنه ليس ضماناً على أن المراجعة التي تم القيام بها وفقاً للمعايير الدولية للمراجعة المعتمدة في المملكة العربية السعودية ستكشف دائماً عن التحريف الجوهري عند وجوده.</p>'
            .'<br><table><tr><td style="width:55%"><p>عن مكتب المراجع الافتراضي محاسبون ومراجعون قانونيون</p><p>المراجع الافتراضي<br>محاسب قانوني - ترخيص رقم (000)</p>'
            .'<p style="font-size:20pt;color:#1a3c8f;font-style:italic">المراجع الافتراضي</p><p>التوقيع: ________________</p><p>الرياض في 15 مارس 2025م</p></td>'
            .'<td style="text-align:center">'.self::stamp().'</td></tr></table>';

        // Statement of financial position.
        $html .= $page.self::head('قائمة المركز المالي', 'كما في 31 ديسمبر 2024م').self::table([
            ['الموجودات', null, null, null, 'h'], ['الموجودات غير المتداولة', null, null, null, 'h'],
            ['ممتلكات وآلات ومعدات، صافي', 4, $s4['ppe'], $s3['ppe']],
            ['مجموع الموجودات غير المتداولة', null, $sum($s4, $nca), $sum($s3, $nca), 't'],
            ['الموجودات المتداولة', null, null, null, 'h'],
            ['مخزون', 5, $s4['inventory'], $s3['inventory']], ['ذمم مدينة تجارية، صافي', 6, $s4['receivables'], $s3['receivables']],
            ['مصروفات مدفوعة مقدماً وأرصدة مدينة أخرى', 7, $s4['prepayments'], $s3['prepayments']], ['مستحق من أطراف ذات علاقة', 8, $s4['due_from_rp'], $s3['due_from_rp']],
            ['النقد وما في حكمه', 9, $s4['cash'], $s3['cash']],
            ['مجموع الموجودات المتداولة', null, $sum($s4, $ca), $sum($s3, $ca), 't'],
            ['مجموع الموجودات', null, $sum($s4, [...$nca, ...$ca]), $sum($s3, [...$nca, ...$ca]), 'tt'],
            ['حقوق الملكية والمطلوبات', null, null, null, 'h'], ['حقوق الملكية', null, null, null, 'h'],
            ['رأس المال', 10, $s4['capital'], $s3['capital']], ['احتياطي نظامي', 11, $s4['reserve'], $s3['reserve']], ['أرباح مبقاة', null, $s4['retained'], $s3['retained']],
            ['مجموع حقوق الملكية', null, $sum($s4, $eq), $sum($s3, $eq), 't'],
            ['المطلوبات غير المتداولة', null, null, null, 'h'], ['مخصص مكافأة نهاية الخدمة للموظفين', 12, $s4['eosb'], $s3['eosb']],
            ['مجموع المطلوبات غير المتداولة', null, $sum($s4, $ncl), $sum($s3, $ncl), 't'],
            ['المطلوبات المتداولة', null, null, null, 'h'],
            ['ذمم دائنة تجارية', null, $s4['payables'], $s3['payables']], ['مصروفات مستحقة وأرصدة دائنة أخرى', 13, $s4['accruals'], $s3['accruals']],
            ['التزامات عقود - دفعات مقدمة من العملاء', null, $s4['contract_liabilities'], $s3['contract_liabilities']],
            ['مستحق إلى أطراف ذات علاقة', 8, $s4['due_to_rp'], $s3['due_to_rp']], ['مخصص الزكاة', 14, $s4['zakat'], $s3['zakat']], ['مخصص ضريبة الدخل', 14, $s4['tax'], $s3['tax']],
            ['مجموع المطلوبات المتداولة', null, $sum($s4, $cl), $sum($s3, $cl), 't'],
            ['مجموع المطلوبات', null, $sum($s4, [...$ncl, ...$cl]), $sum($s3, [...$ncl, ...$cl]), 't'],
            ['مجموع حقوق الملكية والمطلوبات', null, $sum($s4, [...$eq, ...$ncl, ...$cl]), $sum($s3, [...$eq, ...$ncl, ...$cl]), 'tt'],
        ]).'<p style="font-size:9pt">تعتبر الإيضاحات المرفقة من (1) إلى (19) جزءاً لا يتجزأ من هذه القوائم المالية.</p>';

        // Income statement.
        $html .= $page.self::head('قائمة الدخل الشامل', 'للسنة المنتهية في 31 ديسمبر 2024م').self::table([
            ['الإيرادات', 15, $i4['revenue'], $i3['revenue']], ['تكلفة الإيرادات', 16, $i4['cost'], $i3['cost']], ['مجمل الربح', null, $i4['gross'], $i3['gross'], 't'],
            ['مصروفات بيع وتوزيع', 17, $i4['selling'], $i3['selling']], ['مصروفات عمومية وإدارية', 18, $i4['admin'], $i3['admin']],
            ['خسائر الانخفاض في قيمة الذمم المدينة التجارية', 6, $i4['impairment'], $i3['impairment']],
            ['الربح من العمليات', null, $i4['operating'], $i3['operating'], 't'], ['إيرادات أخرى', null, $i4['other'], $i3['other']],
            ['صافي الربح قبل الزكاة وضريبة الدخل', null, $i4['pbz'], $i3['pbz'], 't'], ['الزكاة', 14, $i4['zakat'], $i3['zakat']], ['ضريبة الدخل', 14, $i4['tax'], $i3['tax']],
            ['صافي ربح السنة', null, $i4['net'], $i3['net'], 't'], ['الدخل الشامل الآخر', null, 0, 0], ['إجمالي الدخل الشامل للسنة', null, $i4['net'], $i3['net'], 'tt'],
        ], ['2024م', '2023م']);

        // Changes in equity.
        $re22 = B::OPENING_RETAINED;
        $row = fn ($l, $a, $b, $c, $cls = '') => '<tr class="'.$cls.'"><td>'.$l.'</td><td class="n">'.self::money($a).'</td><td class="n">'.self::money($b).'</td><td class="n">'.self::money($c).'</td><td class="n">'.self::money($a + $b + $c).'</td></tr>';
        $html .= $page.self::head('قائمة التغيرات في حقوق الملكية', 'للسنة المنتهية في 31 ديسمبر 2024م')
            .'<table><tr><th></th><th class="n">رأس المال</th><th class="n">احتياطي نظامي</th><th class="n">أرباح مبقاة</th><th class="n">المجموع</th></tr>'
            .$row('الرصيد في 1 يناير 2023م', 100000, 30000, $re22, 'h').$row('صافي ربح السنة', 0, 0, $i3['net']).$row('الدخل الشامل الآخر', 0, 0, 0)
            .$row('الرصيد في 31 ديسمبر 2023م', 100000, 30000, $re22 + $i3['net'], 't')
            .$row('صافي ربح السنة', 0, 0, $i4['net']).$row('الدخل الشامل الآخر', 0, 0, 0)
            .$row('الرصيد في 31 ديسمبر 2024م', 100000, 30000, $re22 + $i3['net'] + $i4['net'], 'tt').'</table>';

        // Cash flow.
        $o4 = $c4['operating'];
        $o3 = $c3['operating'];
        $html .= $page.self::head('قائمة التدفقات النقدية', 'للسنة المنتهية في 31 ديسمبر 2024م').self::table([
            ['التدفقات النقدية من الأنشطة التشغيلية', null, null, null, 'h'], ['صافي الربح قبل الزكاة وضريبة الدخل', null, $o4['pbz'], $o3['pbz']],
            ['تعديلات لتسوية صافي الربح مع صافي النقد من الأنشطة التشغيلية:', null, null, null, 'h'],
            ['استهلاك ممتلكات وآلات ومعدات', 4, $o4['depreciation'], $o3['depreciation']], ['مخصص مكافأة نهاية الخدمة المكون', 12, $o4['eosb_charge'], $o3['eosb_charge']],
            ['خسائر الانخفاض في قيمة الذمم المدينة التجارية', 6, $o4['impairment'], $o3['impairment']],
            ['التغيرات في الموجودات والمطلوبات التشغيلية:', null, null, null, 'h'],
            ['مخزون', null, $o4['inventory'], $o3['inventory']], ['ذمم مدينة تجارية', null, $o4['receivables'], $o3['receivables']],
            ['مصروفات مدفوعة مقدماً وأرصدة مدينة أخرى', null, $o4['prepayments'], $o3['prepayments']], ['مستحق من أطراف ذات علاقة', null, $o4['due_from_rp'], $o3['due_from_rp']],
            ['ذمم دائنة تجارية', null, $o4['payables'], $o3['payables']], ['مصروفات مستحقة وأرصدة دائنة أخرى', null, $o4['accruals'], $o3['accruals']],
            ['التزامات عقود', null, $o4['contract_liabilities'], $o3['contract_liabilities']],
            ['مكافأة نهاية الخدمة المدفوعة', 12, $o4['eosb_paid'], $o3['eosb_paid']], ['الزكاة المدفوعة', 14, $o4['zakat_paid'], $o3['zakat_paid']], ['ضريبة الدخل المدفوعة', 14, $o4['tax_paid'], $o3['tax_paid']],
            ['صافي النقد الناتج من الأنشطة التشغيلية', null, $c4['net_operating'], $c3['net_operating'], 't'],
            ['التدفقات النقدية من الأنشطة الاستثمارية', null, null, null, 'h'], ['مدفوعات لشراء ممتلكات وآلات ومعدات', 4, $c4['investing']['purchases'], $c3['investing']['purchases']],
            ['صافي النقد المستخدم في الأنشطة الاستثمارية', null, $c4['net_investing'], $c3['net_investing'], 't'],
            ['التدفقات النقدية من الأنشطة التمويلية', null, null, null, 'h'], ['مستحق إلى أطراف ذات علاقة', null, $c4['financing']['due_to_rp'], $c3['financing']['due_to_rp']],
            ['صافي النقد الناتج من الأنشطة التمويلية', null, $c4['net_financing'], $c3['net_financing'], 't'],
            ['صافي التغير في النقد وما في حكمه', null, $c4['net'], $c3['net'], 't'], ['النقد وما في حكمه في بداية السنة', null, $c4['opening'], $c3['opening']],
            ['النقد وما في حكمه في نهاية السنة', 9, $c4['closing'], $c3['closing'], 'tt'],
        ], ['2024م', '2023م']);

        $html .= $page.$this->priorNotes();

        return $this->pdf('prior-statements-2024.pdf', $html, 'القوائم المالية 2024 - '.B::NAME_AR);
    }

    private function priorNotes(): string
    {
        [$b4, $b3] = [B::balances(2024), B::balances(2023)];
        [$s4, $s3] = [B::sofp(2024), B::sofp(2023)];
        [$i4, $i3] = [B::income(2024), B::income(2023)];
        $two = fn (array $rows, string $cls = 'grid') => '<table class="'.$cls.'"><tr><th></th><th class="n">2024م</th><th class="n">2023م</th></tr>'
            .implode('', array_map(fn ($r) => '<tr class="'.($r[3] ?? '').'"><td>'.$r[0].'</td><td class="n">'.self::money($r[1]).'</td><td class="n">'.self::money($r[2]).'</td></tr>', $rows)).'</table>';
        $h = self::head('إيضاحات حول القوائم المالية', 'للسنة المنتهية في 31 ديسمبر 2024م');
        $h .= '<h3>1- التكوين والنشاط</h3><p>'.B::NAME_AR.' ("الشركة") شركة ذات مسؤولية محدودة مسجلة في مدينة '.B::CITY.' بموجب السجل التجاري رقم '.B::CR.' الصادر بتاريخ 1442/05/10هـ الموافق 2020/12/25م. ويتمثل نشاط الشركة في تجارة الجملة والتجزئة في المواد الغذائية والاستهلاكية. يقع المركز الرئيسي للشركة في مدينة الرياض، ولها فرع في مدينة جدة.</p>';
        $h .= '<h3>2- أسس الإعداد</h3><p>أعدت القوائم المالية وفقاً للمعيار الدولي للتقرير المالي للمنشآت الصغيرة والمتوسطة الحجم المعتمد في المملكة العربية السعودية، على أساس التكلفة التاريخية ومبدأ الاستحقاق، وتعرض بالريال السعودي وهو العملة الوظيفية للشركة.</p>';
        $h .= '<h3>3- ملخص السياسات المحاسبية الهامة</h3><p><b>الممتلكات والآلات والمعدات:</b> تظهر بالتكلفة ناقصاً الاستهلاك المتراكم، ويحتسب الاستهلاك بطريقة القسط الثابت بالنسب التالية: الأثاث والمفروشات 10%، السيارات 20%، أجهزة الحاسب الآلي 20%.</p>'
            .'<p><b>المخزون:</b> يقاس بالتكلفة أو صافي القيمة القابلة للتحقق أيهما أقل، وتحدد التكلفة بطريقة المتوسط المرجح.</p>'
            .'<p><b>الإيرادات:</b> تثبت إيرادات بيع البضائع عند انتقال السيطرة إلى العميل بتسليم البضاعة.</p>'
            .'<p><b>مكافأة نهاية الخدمة:</b> يجنب مخصص لمكافأة نهاية الخدمة وفقاً لنظام العمل في المملكة العربية السعودية.</p>'
            .'<p><b>الزكاة وضريبة الدخل:</b> تخضع الشركة للزكاة على حصة الشركاء السعوديين ولضريبة الدخل على حصة الشريك غير السعودي وفقاً لأنظمة هيئة الزكاة والضريبة والجمارك.</p>';

        // PPE.
        $p4 = B::ppe(2024);
        $p3 = B::ppe(2023);
        $cats = array_keys(B::CATEGORIES);
        $line = fn (string $label, callable $f, string $cls = '') => '<tr class="'.$cls.'"><td>'.$label.'</td>'.implode('', array_map(fn ($c) => '<td class="n">'.self::money($f($c)).'</td>', $cats)).'<td class="n">'.self::money(array_sum(array_map($f, $cats))).'</td></tr>';
        $h .= '<pagebreak /><h3>4- الممتلكات والآلات والمعدات، صافي</h3><table class="grid"><tr><th></th>'.implode('', array_map(fn ($c) => '<th class="n">'.B::CATEGORIES[$c]['name'].'</th>', $cats)).'<th class="n">المجموع</th></tr>'
            .'<tr class="h"><td colspan="5">التكلفة</td></tr>'
            .$line('الرصيد في 1 يناير 2024م', fn ($c) => $p3[$c]['cost']).$line('إضافات', fn ($c) => $p4[$c]['additions']).$line('الرصيد في 31 ديسمبر 2024م', fn ($c) => $p4[$c]['cost'], 't')
            .'<tr class="h"><td colspan="5">الاستهلاك المتراكم</td></tr>'
            .$line('الرصيد في 1 يناير 2024م', fn ($c) => $p3[$c]['acc']).$line('استهلاك السنة', fn ($c) => $p4[$c]['depreciation']).$line('الرصيد في 31 ديسمبر 2024م', fn ($c) => $p4[$c]['acc'], 't')
            .'<tr class="h"><td colspan="5">صافي القيمة الدفترية</td></tr>'
            .$line('في 31 ديسمبر 2024م', fn ($c) => $p4[$c]['cost'] - $p4[$c]['acc'], 't').$line('في 31 ديسمبر 2023م', fn ($c) => $p3[$c]['cost'] - $p3[$c]['acc'], 't').'</table>';

        $h .= '<h3>5- المخزون</h3>'.$two([['بضاعة بالمستودعات', $s4['inventory'], $s3['inventory']], ['المجموع', $s4['inventory'], $s3['inventory'], 't']]);
        $h .= '<h3>6- الذمم المدينة التجارية، صافي</h3>'.$two([['ذمم مدينة تجارية', $b4['1201'], $b3['1201']], ['يخصم: الانخفاض في قيمة الذمم المدينة التجارية', $b4['1209'], $b3['1209']], ['الصافي', $s4['receivables'], $s3['receivables'], 't']])
            .'<p>حركة الانخفاض في قيمة الذمم المدينة التجارية:</p>'.$two([['الرصيد في بداية السنة', -$b3['1209'], 25000], ['المكون خلال السنة', -$i4['impairment'], -$i3['impairment']], ['الرصيد في نهاية السنة', -$b4['1209'], -$b3['1209'], 't']]);
        $h .= '<h3>7- مصروفات مدفوعة مقدماً وأرصدة مدينة أخرى</h3>'.$two([['إيجار مدفوع مقدماً', $b4['1401'], $b3['1401']], ['سلف الموظفين', $b4['1402'], $b3['1402']], ['دفعات مقدمة للموردين', $b4['1403'], $b3['1403']], ['المجموع', $s4['prepayments'], $s3['prepayments'], 't']]);

        $rp = B::RELATED;
        $h .= '<pagebreak /><h3>8- المعاملات والأرصدة مع الأطراف ذات العلاقة</h3><p>تتمثل الأطراف ذات العلاقة في الشركاء والشركات الشقيقة المملوكة لهم. وفيما يلي أهم المعاملات والأرصدة:</p>'
            .'<table class="grid"><tr><th>الطرف</th><th>طبيعة العلاقة</th><th>طبيعة المعاملة</th><th class="n">حجم المعاملات 2024م</th><th class="n">حجم المعاملات 2023م</th></tr>'
            .'<tr><td>'.$rp['sister']['name'].'</td><td>'.$rp['sister']['relation'].'</td><td>'.$rp['sister']['nature'].'</td><td class="n">'.self::money($rp['sister']['volume'][2024]).'</td><td class="n">'.self::money($rp['sister']['volume'][2023]).'</td></tr>'
            .'<tr><td>'.$rp['partner']['name'].'</td><td>'.$rp['partner']['relation'].'</td><td>'.$rp['partner']['nature'].'</td><td class="n">'.self::money($rp['partner']['volume'][2024]).'</td><td class="n">'.self::money($rp['partner']['volume'][2023]).'</td></tr></table>'
            .'<p>أ) مستحق من أطراف ذات علاقة:</p>'.$two([[$rp['sister']['name'], $b4['1501'], $b3['1501']]])
            .'<p>ب) مستحق إلى أطراف ذات علاقة:</p>'.$two([['جاري الشريك '.$rp['partner']['name'], -$b4['2401'], -$b3['2401']]]);
        $h .= '<h3>9- النقد وما في حكمه</h3>'.$two([['نقد بالصندوق', $b4['1101'], $b3['1101']], ['نقد لدى البنوك - حسابات جارية', $b4['1102'] + max($b4['1103'], 0), $b3['1102'] + max($b3['1103'], 0)], ['المجموع', $s4['cash'], $s3['cash'], 't']]);
        $h .= '<h3>10- رأس المال</h3><p>حدد رأس مال الشركة بمبلغ 100,000 ريال سعودي مقسم إلى 1,000 حصة متساوية القيمة، قيمة كل حصة 100 ريال سعودي، موزعة على الشركاء كما يلي:</p>'
            .'<table class="grid"><tr><th>الشريك</th><th>الجنسية</th><th class="n">عدد الحصص</th><th class="n">القيمة</th><th class="n">النسبة</th></tr>'
            .implode('', array_map(fn ($p) => '<tr><td>'.$p['name'].'</td><td>'.$p['nationality'].'</td><td class="n">'.number_format($p['shares']).'</td><td class="n">'.number_format($p['shares'] * 100).'</td><td class="n">'.($p['shares'] / 10).'%</td></tr>', B::PARTNERS))
            .'<tr class="t"><td>المجموع</td><td></td><td class="n">1,000</td><td class="n">100,000</td><td class="n">100%</td></tr></table>';
        $h .= '<h3>11- الاحتياطي النظامي</h3><p>وفقاً لعقد تأسيس الشركة كانت الشركة تجنب 10% من صافي الربح لتكوين احتياطي نظامي حتى بلغ 30% من رأس المال، وقد بلغ الاحتياطي هذا الحد، ولا يوجد تحويل خلال السنة.</p>';

        $e = B::EOSB_MOVES;
        $h .= '<pagebreak /><h3>12- مخصص مكافأة نهاية الخدمة للموظفين</h3>'.$two([['الرصيد في بداية السنة', B::eosbAt(2023), 105000], ['المكون خلال السنة', $e[2024][0], $e[2023][0]], ['المدفوع خلال السنة', -$e[2024][1], -$e[2023][1]], ['الرصيد في نهاية السنة', B::eosbAt(2024), B::eosbAt(2023), 't']]);
        $h .= '<h3>13- مصروفات مستحقة وأرصدة دائنة أخرى</h3>'.$two([['مصروفات مستحقة', -$b4['2102'], -$b3['2102']], ['ضريبة القيمة المضافة المستحقة', -$b4['2103'], -$b3['2103']], ['المجموع', $s4['accruals'], $s3['accruals'], 't']]);
        $h .= '<h3>14- الزكاة وضريبة الدخل</h3><p>أ) الوعاء الزكوي:</p>'.$two([['رأس المال', 100000, 100000], ['الاحتياطي النظامي', 30000, 30000],
                ['الأرباح المبقاة في بداية السنة', 604000, 450000], ['المخصصات في بداية السنة', 123000, 110000], ['مستحق إلى أطراف ذات علاقة', 60000, 50000],
                ['صافي الربح المعدل', 389500, 300000], ['يخصم: صافي الممتلكات والآلات والمعدات', -186500, -160000], ['الوعاء الزكوي', 1120000, 880000, 't'],
                ['الزكاة المستحقة (2.5%)', 28000, 22000, 't']])
            .'<p>ب) حركة مخصص الزكاة:</p>'.$two([['الرصيد في بداية السنة', 22000, 18000], ['المكون خلال السنة', 28000, 22000], ['المدفوع خلال السنة', -22000, -18000], ['الرصيد في نهاية السنة', 28000, 22000, 't']])
            .'<p>ج) حركة مخصص ضريبة الدخل:</p>'.$two([['الرصيد في بداية السنة', 5000, 4000], ['المكون خلال السنة', 6000, 5000], ['المدفوع خلال السنة', -5000, -4000], ['الرصيد في نهاية السنة', 6000, 5000, 't']])
            .'<p>قدمت الشركة إقراراتها الزكوية والضريبية حتى عام 2023م وحصلت على شهادة سارية.</p>';
        $h .= '<pagebreak /><h3>15- الإيرادات</h3>'.$two([['مبيعات بضائع', $i4['revenue'], $i3['revenue']], ['المجموع', $i4['revenue'], $i3['revenue'], 't']]);
        $h .= '<h3>16- تكلفة الإيرادات</h3>'.$two([['تكلفة البضاعة المباعة', -$i4['cost'], -$i3['cost']], ['المجموع', -$i4['cost'], -$i3['cost'], 't']]);
        $h .= '<h3>17- مصروفات بيع وتوزيع</h3>'.$two([['رواتب وعمولات مندوبي المبيعات', 110000, 100000], ['دعاية وإعلان', 40000, 35000], ['مصروفات نقل وتوزيع', 30000, 25000], ['المجموع', -$i4['selling'], -$i3['selling'], 't']]);
        $a4 = B::PRIOR_PL[2024]['admin_items'];
        $a3 = B::PRIOR_PL[2023]['admin_items'];
        $rows = [];
        foreach ($a4 as $k => $v) {
            $rows[] = [$k, $v, $a3[$k]];
        }
        $rows[] = ['استهلاك ممتلكات وآلات ومعدات', B::depreciation(2024), B::depreciation(2023)];
        $rows[] = ['أخرى', B::PRIOR_PL[2024]['admin'] - array_sum($a4), B::PRIOR_PL[2023]['admin'] - array_sum($a3)];
        $rows[] = ['المجموع', -$i4['admin'], -$i3['admin'], 't'];
        $h .= '<h3>18- مصروفات عمومية وإدارية</h3>'.$two($rows);
        $h .= '<h3>19- اعتماد القوائم المالية</h3><p>اعتمدت هذه القوائم المالية من قبل الشركاء بتاريخ 15 مارس 2025م.</p>';

        return $h;
    }

    /** The office's stamp (a made-up one): a blue double circle with its name and licence. */
    private static function stamp(): string
    {
        return '<div style="width:150pt;height:150pt;border:3pt double #1a3c8f;border-radius:75pt;color:#1a3c8f;text-align:center;padding-top:42pt;font-size:10pt;font-weight:bold">'
            .'مكتب المراجع الافتراضي<br>محاسبون ومراجعون قانونيون<br>ترخيص رقم (000)<br>الرياض</div>';
    }

    /** The management's policy for the allowance (the ageing's rates). */
    public function eclPolicy(): string
    {
        $html = self::css().self::head('سياسة تكوين مخصص الديون المشكوك في تحصيلها', 'المعتمدة من الإدارة بتاريخ 1 يناير 2025م')
            .'<p>تقوم الشركة في نهاية كل سنة مالية بتقدير الخسائر الائتمانية المتوقعة على الذمم المدينة التجارية باستخدام جدول أعمار الديون ونسب الخسائر التاريخية المعدلة بالمعلومات المستقبلية، وذلك على النحو التالي:</p>'
            .'<table class="grid"><tr><th>فترة التأخير</th><th class="n">نسبة الخسارة المتوقعة</th></tr><tr><td>من 0 إلى 90 يوماً</td><td class="n">0.5%</td></tr>'
            .'<tr><td>من 91 إلى 180 يوماً</td><td class="n">3%</td></tr><tr><td>من 181 إلى 365 يوماً</td><td class="n">15%</td></tr><tr><td>أكثر من سنة</td><td class="n">60%</td></tr></table>'
            .'<p>لا يحتسب مخصص على الأرصدة الدائنة للعملاء، وتعدم الديون بقرار من المدير بعد استنفاد وسائل التحصيل.</p>'
            .'<table><tr><td><p>المدير: أحمد سالم العتيبي</p><p style="font-size:20pt;color:#1a3c8f;font-style:italic">أحمد العتيبي</p></td><td style="text-align:center">'
            .'<div style="width:140pt;height:140pt;border:3pt double #8f1a1a;border-radius:70pt;color:#8f1a1a;text-align:center;padding-top:44pt;font-size:10pt;font-weight:bold">'.B::NAME_AR.'<br>س.ت '.B::CR.'<br>الرياض</div></td></tr></table>';

        return $this->pdf('ecl-policy-2025.pdf', $html, 'سياسة مخصص الديون - '.B::NAME_AR);
    }

    public function registration(): string
    {
        $html = self::css().'<div style="border:2px solid #333;padding:14pt"><h1>وزارة التجارة - السجل التجاري</h1><h2>'.self::MARK.'</h2><br>'
            .'<table class="grid">'
            .'<tr><td>اسم المنشأة</td><td>'.B::NAME_AR.'</td></tr>'
            .'<tr><td>الاسم باللغة الإنجليزية</td><td>'.B::NAME_EN.'</td></tr>'
            .'<tr><td>رقم السجل التجاري</td><td>'.B::CR.'</td></tr>'
            .'<tr><td>الرقم الموحد</td><td>7009990011</td></tr>'
            .'<tr><td>نوع الكيان</td><td>شركة ذات مسؤولية محدودة</td></tr>'
            .'<tr><td>تاريخ الإصدار</td><td>1442/05/10هـ الموافق 2020/12/25م</td></tr>'
            .'<tr><td>تاريخ الانتهاء</td><td>1448/05/10هـ</td></tr>'
            .'<tr><td>المدينة</td><td>'.B::CITY.'</td></tr>'
            .'<tr><td>رأس المال</td><td>100,000 ريال سعودي</td></tr>'
            .'<tr><td>النشاط</td><td>تجارة الجملة والتجزئة في المواد الغذائية والاستهلاكية</td></tr>'
            .'<tr><td>المدير</td><td>أحمد سالم العتيبي</td></tr>'
            .'</table></div>';

        return $this->pdf('commercial-registration.pdf', $html, 'السجل التجاري - '.B::NAME_AR);
    }

    public function articles(): string
    {
        $rows = implode('', array_map(fn ($p) => '<tr><td>'.$p['name'].'</td><td>'.$p['nationality'].'</td><td class="n">'.number_format($p['shares']).'</td><td class="n">'.number_format($p['shares'] * 100).'</td><td class="n">'.($p['shares'] / 10).'%</td></tr>', B::PARTNERS));
        $html = self::css().'<h1>عقد تأسيس</h1><h1>'.B::NAME_AR.'</h1><h2>شركة ذات مسؤولية محدودة</h2><h2>'.self::MARK.'</h2><br>'
            .'<p>إنه في يوم الخميس الموافق 2020/12/10م تم الاتفاق بين كل من الشركاء الموقعين أدناه على تأسيس شركة ذات مسؤولية محدودة وفقاً لنظام الشركات ولأحكام هذا العقد:</p>'
            .'<h3>المادة الأولى: اسم الشركة</h3><p>'.B::NAME_AR.' (شركة ذات مسؤولية محدودة).</p>'
            .'<h3>المادة الثانية: أغراض الشركة</h3><p>تجارة الجملة والتجزئة في المواد الغذائية والاستهلاكية.</p>'
            .'<h3>المادة الثالثة: المركز الرئيسي</h3><p>يقع المركز الرئيسي للشركة في مدينة الرياض، ويجوز لها فتح فروع داخل المملكة.</p>'
            .'<h3>المادة الرابعة: مدة الشركة</h3><p>مدة الشركة خمس وعشرون سنة تبدأ من تاريخ قيدها في السجل التجاري.</p>'
            .'<h3>المادة الخامسة: رأس المال</h3><p>حدد رأس مال الشركة بمبلغ (100,000) مائة ألف ريال سعودي، مقسم إلى (1,000) ألف حصة نقدية متساوية القيمة، قيمة كل حصة (100) مائة ريال سعودي، وزعت على الشركاء على النحو التالي:</p>'
            .'<table class="grid"><tr><th>اسم الشريك</th><th>الجنسية</th><th class="n">عدد الحصص</th><th class="n">قيمة الحصص</th><th class="n">النسبة</th></tr>'.$rows
            .'<tr class="t"><td>المجموع</td><td></td><td class="n">1,000</td><td class="n">100,000</td><td class="n">100%</td></tr></table>'
            .'<h3>المادة السادسة: الإدارة</h3><p>يتولى إدارة الشركة السيد/ أحمد سالم العتيبي بصفته مديراً للشركة.</p>'
            .'<h3>المادة السابعة: السنة المالية</h3><p>تبدأ السنة المالية للشركة في الأول من يناير وتنتهي في الحادي والثلاثين من ديسمبر من كل سنة.</p>'
            .'<h3>المادة الثامنة: توزيع الأرباح</h3><p>توزع الأرباح الصافية على الشركاء بنسبة حصصهم في رأس المال بعد خصم المصروفات العمومية والتكاليف الأخرى.</p>';

        return $this->pdf('articles-of-association.pdf', $html, 'عقد التأسيس - '.B::NAME_AR);
    }
}
