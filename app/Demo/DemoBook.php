<?php

namespace App\Demo;

/**
 * The full-cycle example's company (2026-12-21): «شركة الواحة الافتراضية للتجارة», a made-up Saudi LLC whose books run from
 * 2022 to 2025, every figure worked out here so that its files agree with each other: last year's issued statements (2024,
 * with 2023), this year's trial balance (2025: opening = 2024's closing), the customers' and suppliers' analyses, the
 * receivables' ageing, the employees for the end-of-service benefits, the fixed-asset register, the prepaid schedule, the
 * payroll and the sales listing.
 *
 * Its 2025 books carry the errors an audit should find, each known here with its amount (DemoBook::planted()):
 *  - the end-of-service provision below the recalculation;
 *  - the medical insurance prepaid for more months than are left;
 *  - the receivables' allowance below the ageing's expected credit losses;
 *  - a customer in credit and a supplier in debit (presented on the other side);
 *  - the sister company among the customers (a related party);
 *  - a bank account overdrawn.
 * Nothing in it is a real company, person or registration.
 */
final class DemoBook
{
    public const NAME_AR = 'شركة الواحة الافتراضية للتجارة';
    public const NAME_EN = 'Al Waha Virtual Trading Company';
    public const CR = '1010999001';
    public const CITY = 'الرياض';
    public const YEAR = 2025;
    public const OPENING_RETAINED = 400000.0;   // 1 January 2023 (credit)
    public const EOSB_UNDERSTATED = 16500.0;

    /** Accounts: number => [name, key]. */
    public const ACCOUNTS = [
        '1101' => 'الصندوق',
        '1102' => 'البنك الأهلي السعودي - حساب جاري',
        '1103' => 'بنك الرياض - حساب جاري',
        '1201' => 'العملاء',
        '1209' => 'مخصص ديون مشكوك في تحصيلها',
        '1301' => 'المخزون - بضاعة بالمستودعات',
        '1401' => 'إيجار مدفوع مقدماً',
        '1402' => 'سلف الموظفين',
        '1403' => 'دفعات مقدمة للموردين',
        '1404' => 'تأمين طبي مدفوع مقدماً',
        '1501' => 'جاري شركة الواحة للخدمات اللوجستية - شركة شقيقة',
        '1601' => 'الأثاث والمفروشات',
        '1602' => 'السيارات',
        '1603' => 'أجهزة الحاسب الآلي',
        '1611' => 'مجمع إهلاك الأثاث والمفروشات',
        '1612' => 'مجمع إهلاك السيارات',
        '1613' => 'مجمع إهلاك أجهزة الحاسب الآلي',
        '2101' => 'الموردون',
        '2102' => 'مصروفات مستحقة',
        '2103' => 'ضريبة القيمة المضافة المستحقة',
        '2104' => 'دفعات مقدمة من العملاء',
        '2201' => 'مخصص الزكاة الشرعية',
        '2202' => 'مخصص ضريبة الدخل',
        '2301' => 'مخصص مكافأة نهاية الخدمة',
        '2401' => 'جاري الشريك أحمد سالم العتيبي',
        '3101' => 'رأس المال',
        '3102' => 'الاحتياطي النظامي',
        '3201' => 'الأرباح المبقاة',
        '4101' => 'إيرادات المبيعات',
        '4102' => 'مردودات ومسموحات المبيعات',
        '4201' => 'إيرادات أخرى',
        '4202' => 'أرباح بيع أصول ثابتة',
        '5101' => 'تكلفة البضاعة المباعة',
        '6101' => 'رواتب وأجور الإدارة',
        '6102' => 'مصروف مكافأة نهاية الخدمة',
        '6103' => 'مصروف الإيجار',
        '6104' => 'مصروف الإهلاك',
        '6105' => 'كهرباء ومياه',
        '6106' => 'مصروف التأمين الطبي',
        '6107' => 'أتعاب مهنية واستشارات',
        '6108' => 'مصروفات بنكية',
        '6201' => 'رواتب وعمولات مندوبي المبيعات',
        '6202' => 'دعاية وإعلان',
        '6203' => 'مصروفات نقل وتوزيع',
    ];

    /** Balance-sheet accounts other than the fixed assets and the plugs (bank 1102, retained earnings): year end, debit +. */
    private const BALANCES = [
        '1101' => [2022 => 3000, 2023 => 4000, 2024 => 5000, 2025 => 6500],
        '1103' => [2022 => 0, 2023 => 0, 2024 => 0, 2025 => -35000],
        '1201' => [2022 => 450000, 2023 => 520000, 2024 => 600000, 2025 => 820000],
        '1209' => [2022 => -25000, 2023 => -40000, 2024 => -60000, 2025 => -60000],
        '1301' => [2022 => 280000, 2023 => 300000, 2024 => 350000, 2025 => 410000],
        '1401' => [2022 => 45000, 2023 => 50000, 2024 => 60000, 2025 => 66000],
        '1402' => [2022 => 8000, 2023 => 10000, 2024 => 15000, 2025 => 18000],
        '1403' => [2022 => 15000, 2023 => 20000, 2024 => 25000, 2025 => 30000],
        '1404' => [2022 => 0, 2023 => 0, 2024 => 0, 2025 => 24000],
        '1501' => [2022 => 20000, 2023 => 30000, 2024 => 40000, 2025 => 55000],
        '2101' => [2022 => -330000, 2023 => -380000, 2024 => -420000, 2025 => -455000],
        '2102' => [2022 => -35000, 2023 => -40000, 2024 => -45000, 2025 => -52000],
        '2103' => [2022 => -15000, 2023 => -18000, 2024 => -20000, 2025 => -26000],
        '2104' => [2022 => -20000, 2023 => -25000, 2024 => -30000, 2025 => -22000],
        '2201' => [2022 => -18000, 2023 => -22000, 2024 => -28000, 2025 => 0],
        '2202' => [2022 => -4000, 2023 => -5000, 2024 => -6000, 2025 => 0],
        '2401' => [2022 => -40000, 2023 => -50000, 2024 => -60000, 2025 => -70000],
        '3101' => [2022 => -100000, 2023 => -100000, 2024 => -100000, 2025 => -100000],
        '3102' => [2022 => -30000, 2023 => -30000, 2024 => -30000, 2025 => -30000],
    ];

    /** The fixed-asset register: [code, name, category, bought, cost, rate %, sold on, proceeds]. */
    public const REGISTER = [
        ['F1', 'أثاث مكاتب الإدارة', 'furniture', '2020-01-01', 60000, 10, null, null],
        ['F2', 'أثاث صالة العرض', 'furniture', '2022-07-01', 30000, 10, null, null],
        ['F3', 'مكاتب وكراسي الموظفين', 'furniture', '2023-01-01', 10000, 10, null, null],
        ['F4', 'أثاث فرع جدة', 'furniture', '2024-01-01', 20000, 10, null, null],
        ['F5', 'أرفف المستودع', 'furniture', '2025-01-01', 15000, 10, null, null],
        ['V1', 'شاحنة توزيع ايسوزو', 'vehicles', '2021-01-01', 80000, 20, null, null],
        ['V2', 'سيارة صالون للإدارة', 'vehicles', '2022-01-01', 40000, 20, '2025-06-30', 15000],
        ['V3', 'شاحنة نقل صغيرة', 'vehicles', '2023-01-01', 40000, 20, null, null],
        ['V4', 'سيارة مندوب مبيعات', 'vehicles', '2024-01-01', 40000, 20, null, null],
        ['P1', 'أجهزة حاسب ومخدم', 'computers', '2021-01-01', 30000, 20, null, null],
        ['P2', 'أجهزة حاسب محمولة', 'computers', '2023-01-01', 10000, 20, null, null],
        ['P3', 'طابعات وماسحات', 'computers', '2024-01-01', 10000, 20, null, null],
        ['P4', 'نقاط بيع', 'computers', '2025-01-01', 12000, 20, null, null],
    ];

    public const CATEGORIES = [
        'furniture' => ['cost' => '1601', 'acc' => '1611', 'name' => 'أثاث ومفروشات'],
        'vehicles'  => ['cost' => '1602', 'acc' => '1612', 'name' => 'سيارات'],
        'computers' => ['cost' => '1603', 'acc' => '1613', 'name' => 'أجهزة حاسب آلي'],
    ];

    /** The partners (articles of association): 1,000 shares of 100 riyals. */
    public const PARTNERS = [
        ['name' => 'أحمد سالم العتيبي', 'nationality' => 'سعودي', 'shares' => 500],
        ['name' => 'فهد ناصر القحطاني', 'nationality' => 'سعودي', 'shares' => 300],
        ['name' => 'محمود علي حسن', 'nationality' => 'مصري', 'shares' => 200],
    ];

    public const CUSTOMERS = [
        ['C001', 'مؤسسة النور التجارية', 185000, [150000, 25000, 10000, 0]],
        ['C002', 'شركة الأفق للمقاولات', 140000, [100000, 20000, 10000, 10000]],
        ['C003', 'مؤسسة الريان للتجارة', 95000, [0, 0, 15000, 80000]],
        ['C004', 'شركة البيان الحديثة', 120000, [90000, 20000, 10000, 0]],
        ['C005', 'مؤسسة السلام للتوريدات', 60000, [30000, 10000, 10000, 10000]],
        ['C006', 'شركة المدار التجارية', 75000, [50000, 10000, 5000, 10000]],
        ['C007', 'مؤسسة الجود', 48000, [0, 0, 8000, 40000]],
        ['C008', 'شركة الرواد المتحدة', 92000, [70000, 12000, 10000, 0]],
        ['C009', 'مؤسسة الفجر للتجارة', -45000, null],
        ['C010', 'شركة الواحة للخدمات اللوجستية', 50000, [40000, 10000, 0, 0]],
    ];

    /** The expected-credit-loss rates by age: 0-90, 91-180, 181-365 days, over a year. */
    public const ECL_RATES = [0.005, 0.03, 0.15, 0.60];

    public const SUPPLIERS = [
        ['S001', 'شركة التوريدات الخليجية', -150000],
        ['S002', 'مؤسسة المصدر للتجارة', -95000],
        ['S003', 'شركة النقل السريع', -60000],
        ['S004', 'مؤسسة الإمداد', -48000],
        ['S005', 'شركة المستودعات المتحدة', -70000],
        ['S006', 'مؤسسة الشروق', -30000],
        ['S007', 'شركة الأمانة للتغليف', 18000],
        ['S008', 'مؤسسة الوفاء', -20000],
    ];

    /** Employees at 31 December 2025: [name, nationality, joined, basic, housing, other, department]. */
    public const EMPLOYEES = [
        ['خالد عبدالله الحربي', 'سعودي', '2016-03-01', 6000, 1500, 500, 'admin'],
        ['سارة محمد الشهري', 'سعودية', '2019-09-01', 4500, 1125, 375, 'admin'],
        ['عمر يوسف المالكي', 'سعودي', '2021-01-01', 3500, 875, 125, 'admin'],
        ['راجيش كومار', 'هندي', '2017-05-01', 2400, 600, 200, 'admin'],
        ['أحمد فتحي عبدالرحمن', 'مصري', '2020-02-01', 3200, 800, 200, 'admin'],
        ['نورة سعد الدوسري', 'سعودية', '2023-04-01', 2600, 650, 150, 'admin'],
        ['محمد إقبال', 'باكستاني', '2018-08-01', 2000, 500, 200, 'admin'],
        ['ياسر حسن الزهراني', 'سعودي', '2022-06-01', 3600, 900, 300, 'sales'],
        ['فيصل تركي العنزي', 'سعودي', '2024-02-01', 3000, 750, 250, 'sales'],
        ['جون باترك', 'فلبيني', '2019-01-01', 2200, 550, 250, 'sales'],
        ['طارق سمير النجار', 'أردني', '2021-11-01', 3000, 750, 250, 'sales'],
        ['ماجد علي القرني', 'سعودي', '2025-03-01', 2800, 700, 200, 'sales'],
    ];


    /** The year's profit and loss accounts other than depreciation and the gain on disposal (2025, debit +). */
    private const PL_2025 = [
        '4101' => -4600000, '4102' => 60000, '4201' => -8000, '5101' => 3200000,
        '6101' => 0, '6102' => 0, '6103' => 126000, '6105' => 18000, '6106' => 12000, '6107' => 25000, '6108' => 4000,
        '6201' => 0, '6202' => 45000, '6203' => 30000,
    ];

    /** Prior years' income statements (as issued): revenue, cost, selling, admin (without depreciation), impairment, other income, zakat, tax. */
    public const PRIOR_PL = [
        2023 => ['revenue' => 2600000, 'cost' => 1850000, 'selling' => 160000, 'admin' => 300000, 'impairment' => 15000, 'other' => 6000, 'zakat' => 22000, 'tax' => 5000,
            'admin_items' => ['رواتب وأجور' => 190000, 'مكافأة نهاية الخدمة' => 25000, 'إيجار' => 90000]],
        2024 => ['revenue' => 3000000, 'cost' => 2100000, 'selling' => 180000, 'admin' => 340000, 'impairment' => 20000, 'other' => 10000, 'zakat' => 28000, 'tax' => 6000,
            'admin_items' => ['رواتب وأجور' => 215000, 'مكافأة نهاية الخدمة' => 28000, 'إيجار' => 110000]],
    ];

    /** End-of-service movements: charge and paid per year (2023, 2024), and paid in 2025. */
    public const EOSB_MOVES = [2023 => [25000, 7000], 2024 => [28000, 10000], 2025 => [null, 8000]];

    public const DIVIDENDS_2025 = 80000.0;

    /** The sister company's transactions (services bought from it) and the partner's financing, per year. */
    public const RELATED = [
        'sister' => ['name' => 'شركة الواحة للخدمات اللوجستية', 'relation' => 'شركة شقيقة', 'nature' => 'خدمات نقل وتمويل', 'volume' => [2023 => 18000, 2024 => 25000, 2025 => 30000]],
        'partner' => ['name' => 'أحمد سالم العتيبي', 'relation' => 'شريك', 'nature' => 'حساب جاري - تمويل', 'volume' => [2023 => 10000, 2024 => 10000, 2025 => 10000]],
    ];

    // ---------------------------------------------------------------- the fixed assets

    /** Months of an item's use in a year (bought on the 1st of a month; sold at the end of one). */
    private static function months(array $item, int $year): int
    {
        [$by, $bm] = array_map('intval', explode('-', $item[3]));
        if ($year < $by) {
            return 0;
        }
        $from = $year === $by ? $bm : 1;
        $to = 12;
        if ($item[6] !== null) {
            [$sy, $sm] = array_map('intval', explode('-', $item[6]));
            if ($year > $sy) {
                return 0;
            }
            $year === $sy && $to = $sm;
        }

        return max(0, $to - $from + 1);
    }

    /** An item's depreciation in a year (straight line, never beyond its cost). */
    public static function depreciationOf(array $item, int $year): float
    {
        $before = 0.0;
        for ($y = (int) substr($item[3], 0, 4); $y < $year; $y++) {
            $before += $item[4] * $item[5] / 100 * self::months($item, $y) / 12;
        }
        $charge = $item[4] * $item[5] / 100 * self::months($item, $year) / 12;

        return round(max(0.0, min($charge, $item[4] - $before)), 2);
    }

    /** Per category at a year end: cost, accumulated depreciation; and the year's additions, depreciation, disposals. */
    public static function ppe(int $year): array
    {
        $out = [];
        foreach (self::CATEGORIES as $cat => $_) {
            $out[$cat] = ['cost' => 0.0, 'acc' => 0.0, 'additions' => 0.0, 'depreciation' => 0.0, 'disposal_cost' => 0.0, 'disposal_acc' => 0.0, 'proceeds' => 0.0];
        }
        foreach (self::REGISTER as $item) {
            $c = &$out[$item[2]];
            $bought = (int) substr($item[3], 0, 4);
            $sold = $item[6] !== null ? (int) substr($item[6], 0, 4) : null;
            if ($bought > $year) {
                unset($c);
                continue;
            }
            $acc = 0.0;
            for ($y = $bought; $y <= $year; $y++) {
                $acc += self::depreciationOf($item, $y);
            }
            $bought === $year && $c['additions'] += $item[4];
            $c['depreciation'] += self::depreciationOf($item, $year);
            if ($sold !== null && $sold <= $year) {
                if ($sold === $year) {
                    $c['disposal_cost'] += $item[4];
                    $c['disposal_acc'] += $acc;
                    $c['proceeds'] += $item[7];
                }
                unset($c);
                continue;
            }
            $c['cost'] += $item[4];
            $c['acc'] += $acc;
            unset($c);
        }

        return $out;
    }

    public static function depreciation(int $year): float
    {
        return round(array_sum(array_column(self::ppe($year), 'depreciation')), 2);
    }

    /** The gain on the year's disposals (proceeds − net book value). */
    public static function disposalGain(int $year): float
    {
        $p = self::ppe($year);

        return round(array_sum(array_map(fn ($c) => $c['proceeds'] - ($c['disposal_cost'] - $c['disposal_acc']), $p)), 2);
    }

    // ---------------------------------------------------------------- the people

    /** An employee's end-of-service benefit at 31 December 2025 (Saudi Labour Law art. 84: half a month's wage a year for five years, a month after). */
    public static function eosbOf(array $e): float
    {
        $joined = new \DateTimeImmutable($e[2]);
        $years = ($joined->diff(new \DateTimeImmutable('2025-12-31'))->days + 1) / 365;
        $wage = $e[3] + $e[4];

        return round($wage / 2 * min($years, 5) + $wage * max(0, $years - 5), 2);
    }

    public static function eosbRecalculated(): float
    {
        return round(array_sum(array_map([self::class, 'eosbOf'], self::EMPLOYEES)), 2);
    }

    /** The provision in the books: the recalculation less the planted shortfall, rounded to the riyal. */
    public static function eosbBooked(): float
    {
        return round(self::eosbRecalculated() - self::EOSB_UNDERSTATED);
    }

    /** The year's salaries by department (12 months of basic + housing + other). */
    public static function salaries(string $department): float
    {
        $t = 0.0;
        foreach (self::EMPLOYEES as $e) {
            if ($e[6] === $department) {
                $months = max(0, min(12, 12 - ((int) substr($e[2], 0, 4) === 2025 ? (int) substr($e[2], 5, 2) - 1 : 0)));
                $t += ($e[3] + $e[4] + $e[5]) * $months;
            }
        }

        return $t;
    }

    public static function ecl(): float
    {
        $t = 0.0;
        foreach (self::CUSTOMERS as $c) {
            foreach ($c[3] ?? [] as $i => $amount) {
                $t += $amount * self::ECL_RATES[$i];
            }
        }

        return round($t, 2);
    }

    // ---------------------------------------------------------------- the books

    /** The 2025 profit and loss accounts (debit +). */
    public static function pl2025(): array
    {
        $pl = self::PL_2025;
        $pl['6101'] = self::salaries('admin');
        $pl['6201'] = self::salaries('sales') + 40000;   // and the year's commissions
        $pl['6104'] = self::depreciation(2025);
        $pl['4202'] = -self::disposalGain(2025);
        $eosb = self::eosbBooked();
        $pl['6102'] = round($eosb - self::eosbAt(2024) + self::EOSB_MOVES[2025][1], 2);

        return $pl;
    }

    public static function eosbAt(int $year): float
    {
        $b = 105000.0;
        for ($y = 2023; $y <= min($year, 2024); $y++) {
            $b += self::EOSB_MOVES[$y][0] - self::EOSB_MOVES[$y][1];
        }

        return $year >= 2025 ? self::eosbBooked() : $b;
    }

    /** Net profit (credit +) of a prior year, as issued. */
    public static function priorProfit(int $year): float
    {
        $p = self::PRIOR_PL[$year];

        return $p['revenue'] - $p['cost'] - $p['selling'] - $p['admin'] - self::depreciation($year) - $p['impairment'] + $p['other'] - $p['zakat'] - $p['tax'];
    }

    public static function retainedAt(int $year): float
    {
        $r = self::OPENING_RETAINED;
        for ($y = 2023; $y <= $year; $y++) {
            $r += self::priorProfit($y);
        }

        return $r;
    }

    /**
     * The balances at a year end (debit +): 2022-2024 after closing (retained earnings with the year's profit), 2025 before
     * closing (the profit and loss accounts open, retained earnings at the opening less the dividends). The main bank account
     * is what makes the trial balance balance.
     *
     * @return array<string, float>
     */
    public static function balances(int $year): array
    {
        $b = [];
        foreach (self::BALANCES as $n => $years) {
            $b[$n] = (float) $years[$year];
        }
        $b['2301'] = -self::eosbAt($year);
        foreach (self::ppe($year) as $cat => $c) {
            $b[self::CATEGORIES[$cat]['cost']] = $c['cost'];
            $b[self::CATEGORIES[$cat]['acc']] = -round($c['acc'], 2);
        }
        if ($year < 2025) {
            $b['3201'] = -self::retainedAt($year);
        } else {
            $b['3201'] = -(self::retainedAt(2024) - self::DIVIDENDS_2025);
            foreach (self::pl2025() as $n => $v) {
                $b[$n] = (float) $v;
            }
        }
        $b['1102'] = round(-array_sum($b), 2);
        ksort($b, SORT_STRING);

        return $b;
    }

    /**
     * The 2025 trial balance's rows: opening (2024's closing; the profit and loss accounts nil), the year's debits and
     * credits, closing. The movements are gross (both sides) where an account turns over.
     *
     * @return list<array{number: string, name: string, od: float, oc: float, pd: float, pc: float, cd: float, cc: float}>
     */
    public static function trialBalance(): array
    {
        $open = self::balances(2024);
        $close = self::balances(2025);
        foreach (self::pl2025() as $n => $_) {
            $open[$n] = 0.0;
        }
        $turnover = ['1101' => 85000, '1102' => 5200000, '1103' => 400000, '1201' => 5100000, '1301' => 3150000, '1402' => 30000, '1403' => 120000,
            '1501' => 30000, '2101' => 3300000, '2102' => 160000, '2103' => 590000, '2104' => 90000, '2401' => 10000, '1401' => 60000, '1404' => 12000];
        $special = [
            // Disposal: the car's cost and accumulated depreciation out; the year's depreciation in.
            '1602' => null, '1612' => null, '1601' => null, '1603' => null, '1611' => null, '1613' => null,
            '2201' => [28000, 0], '2202' => [6000, 0], '2301' => [self::EOSB_MOVES[2025][1], null], '3201' => [self::DIVIDENDS_2025, 0], '1209' => [0, 0],
        ];
        $p25 = self::ppe(2025);
        foreach (self::CATEGORIES as $cat => $acc) {
            $special[$acc['cost']] = [$p25[$cat]['additions'], $p25[$cat]['disposal_cost']];
            $special[$acc['acc']] = [round($p25[$cat]['disposal_acc'], 2), round($p25[$cat]['depreciation'], 2)];
        }
        $rows = [];
        foreach (self::ACCOUNTS as $n => $name) {
            $o = round($open[$n] ?? 0.0, 2);
            $c = round($close[$n] ?? 0.0, 2);
            $net = round($c - $o, 2);
            if (array_key_exists($n, $special) && $special[$n] !== null) {
                [$pd, $pc] = $special[$n];
                $pd ??= round($net + $pc, 2);
                $pc ??= round($pd - $net, 2);
            } else {
                $t = (float) ($turnover[$n] ?? 0.0);
                $pd = round($t + max($net, 0), 2);
                $pc = round($t + max(-$net, 0), 2);
            }
            $rows[] = ['number' => $n, 'name' => $name, 'od' => max($o, 0), 'oc' => max(-$o, 0), 'pd' => $pd, 'pc' => $pc, 'cd' => max($c, 0), 'cc' => max(-$c, 0)];
        }

        return $rows;
    }

    // ---------------------------------------------------------------- last year's issued statements

    /** The statement of financial position's lines at a year end (2023, 2024), as issued. */
    public static function sofp(int $year): array
    {
        $b = self::balances($year);
        $ppe = 0.0;
        foreach (self::CATEGORIES as $c) {
            $ppe += $b[$c['cost']] + $b[$c['acc']];
        }

        return [
            'ppe' => $ppe, 'inventory' => $b['1301'], 'receivables' => $b['1201'] + $b['1209'],
            'prepayments' => $b['1401'] + $b['1402'] + $b['1403'] + $b['1404'], 'due_from_rp' => $b['1501'],
            'cash' => $b['1101'] + $b['1102'] + max($b['1103'], 0),
            'capital' => -$b['3101'], 'reserve' => -$b['3102'], 'retained' => -$b['3201'],
            'eosb' => -$b['2301'], 'payables' => -$b['2101'], 'accruals' => -($b['2102'] + $b['2103']), 'contract_liabilities' => -$b['2104'],
            'due_to_rp' => -$b['2401'], 'zakat' => -$b['2201'], 'tax' => -$b['2202'],
        ];
    }

    /** The income statement of a prior year (2023, 2024), credit +. */
    public static function income(int $year): array
    {
        $p = self::PRIOR_PL[$year];
        $gross = $p['revenue'] - $p['cost'];
        $admin = $p['admin'] + self::depreciation($year);
        $operating = $gross - $p['selling'] - $admin - $p['impairment'];
        $pbz = $operating + $p['other'];

        return ['revenue' => $p['revenue'], 'cost' => -$p['cost'], 'gross' => $gross, 'selling' => -$p['selling'], 'admin' => -$admin,
            'impairment' => -$p['impairment'], 'operating' => $operating, 'other' => $p['other'], 'pbz' => $pbz, 'zakat' => -$p['zakat'], 'tax' => -$p['tax'],
            'net' => $pbz - $p['zakat'] - $p['tax']];
    }

    /** The cash flow of a prior year (indirect), from the two balance sheets; `check` = the net change against the cash's. */
    public static function cashFlow(int $year): array
    {
        [$a, $b] = [self::balances($year - 1), self::balances($year)];
        $is = self::income($year);
        $p = self::ppe($year);
        $d = fn (string $n) => $b[$n] - $a[$n];
        $eosb = self::EOSB_MOVES[$year];
        $op = [
            'pbz' => $is['pbz'], 'depreciation' => self::depreciation($year), 'eosb_charge' => $eosb[0], 'impairment' => -$is['impairment'],
            'inventory' => -$d('1301'), 'receivables' => -$d('1201'), 'prepayments' => -($d('1401') + $d('1402') + $d('1403') + $d('1404')), 'due_from_rp' => -$d('1501'),
            'payables' => -$d('2101'), 'accruals' => -($d('2102') + $d('2103')), 'contract_liabilities' => -$d('2104'),
            'eosb_paid' => -$eosb[1], 'zakat_paid' => $a['2201'], 'tax_paid' => $a['2202'],
        ];
        $operating = array_sum($op);
        $investing = ['purchases' => -array_sum(array_column($p, 'additions'))];
        $financing = ['due_to_rp' => -$d('2401')];
        $net = $operating + array_sum($investing) + array_sum($financing);
        $open = self::sofp($year - 1)['cash'];

        return ['operating' => $op, 'net_operating' => $operating, 'investing' => $investing, 'net_investing' => array_sum($investing),
            'financing' => $financing, 'net_financing' => array_sum($financing), 'net' => $net, 'opening' => $open, 'closing' => $open + $net,
            'check' => round($open + $net - self::sofp($year)['cash'], 2)];
    }

    /** The errors planted in the 2025 books, with what the audit should find. */
    public static function planted(): array
    {
        $ins = 36000.0;   // the medical policy: 1 May 2025 to 30 April 2026, paid in full
        return [
            'eosb' => ['book' => self::eosbBooked(), 'correct' => self::eosbRecalculated(), 'difference' => round(self::eosbRecalculated() - self::eosbBooked(), 2)],
            'prepaid_insurance' => ['book' => 24000.0, 'correct' => round($ins * 4 / 12, 2), 'difference' => round(24000 - $ins * 4 / 12, 2)],
            'ecl' => ['book' => 60000.0, 'correct' => self::ecl(), 'difference' => round(self::ecl() - 60000, 2)],
            'customer_in_credit' => ['party' => 'مؤسسة الفجر للتجارة', 'amount' => 45000.0],
            'supplier_in_debit' => ['party' => 'شركة الأمانة للتغليف', 'amount' => 18000.0],
            'related_customer' => ['party' => 'شركة الواحة للخدمات اللوجستية', 'amount' => 50000.0],
            'overdraft' => ['account' => '1103', 'amount' => 35000.0],
        ];
    }
}
