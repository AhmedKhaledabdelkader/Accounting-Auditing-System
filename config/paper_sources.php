<?php

/*
 * Which of the client's documents each working paper and recalculation is prepared from (PaperMaker): the sections of the
 * requirements (config/audit_requirements.php) whose uploads the AI reads for it. A word of the section's name is enough.
 * kind.key => words.
 */
return [
    'max_files' => 12,            // documents read for one paper
    'sheet_rows' => 400,          // rows of a spreadsheet the AI is given, per sheet
    'tb_rows' => 600,             // accounts of the trial balance the AI is given
    /*
     * 2026-12-30: a request the accountant wrote in their own words (not a line of the checklist, not linked by hand to its papers)
     * serves the papers its title speaks of. Patterns on the title compared plainly (RecalcGuide::plain: one alif, ة as ه, ى as ي).
     */
    'titles' => [
        'recalc.eosb' => '/نهايه\s*(ال)?خدمه/u',
        'recalc.depreciation' => '/اهلاك|استهلاك|سجل\s*(ال)?(اصول|ممتلكات)|حركه\s*(ال)?(اصول|ممتلكات)/u',
        'recalc.prepaid' => '/مدفوع\S*\s*مقدم/u',
        'recalc.ecl' => '/اعمار\s*(ال)?(ديون|ذمم|عملاء)|مشكوك|خسائر\s*(ال)?ائتماني/u',
        'recalc.payroll' => '/رواتب|مسير|كش(ف|وف)\s*(ال)?(حساب\S*\s*)?(ال)?بن(ك|وك)/u',
        'recalc.loans' => '/قرض|قروض|تسهيلات|مرابحه/u',
        'paper.sales-cutoff' => '/قطع\s*(ال)?(مبيعات|ايراد)|فواتير\s*(ال)?مبيعات/u',
        'paper.bank-confirmations' => '/مصادق\S*\s*(ال)?بن(ك|وك)/u',
        'paper.customer-confirmations' => '/مصادق\S*\s*(ارصده\s*)?(ال)?(عملاء|عميل|مدين|ذمم\s*(ال)?مدين)/u',
        'paper.supplier-confirmations' => '/مصادق\S*\s*(ارصده\s*)?(ال)?(مورد|دائن|ذمم\s*(ال)?دائن)/u',
        'paper.inventory' => '/مخزون|جرد\s*(ال)?بضا/u',
        'paper.ppe-additions' => '/اضافات\s*(ال)?(اصول|ممتلكات)/u',
        'paper.ppe-movement' => '/(حركه|سجل)\s*(ال)?(اصول|ممتلكات)/u',
        'paper.depreciation-analytics' => '/اهلاك|استهلاك/u',
        'paper.payroll-analytics' => '/رواتب|مسير/u',
        'paper.investment-property' => '/عقار\S*\s*(ال)?استثمار/u',
        'paper.equity-method' => '/شرك\S*\s*(ال)?زميل/u',
        'paper.prepaid-expenses' => '/مدفوع\S*\s*مقدم/u',
        'paper.equity' => '/راس\s*(ال)?مال|حقوق\s*(ال)?(ملكيه|مساهمين|شركاء)/u',
        'paper.loans' => '/قرض|قروض|تمويل|تسهيلات/u',
        'paper.unrecorded-liabilities-a' => '/غير\s*(ال)?مسجل|سداد\S*\s*(ال)?لاحق|مدفوعات\s*(ال)?لاحق|مستحقات/u',
        'paper.unrecorded-liabilities-b' => '/غير\s*(ال)?مسجل|سداد\S*\s*(ال)?لاحق|مدفوعات\s*(ال)?لاحق|مستحقات/u',
    ],
    // A request of the paper's section that is plainly another paper's: a balances' confirmation shows no sales around the year's end.
    'not_titles' => [
        'paper.sales-cutoff' => '/مصادق/u',
    ],
    'sources' => [
        'recalc.eosb' => ['مخصصات', 'المصاريف العمومية', 'عامة'],
        'recalc.depreciation' => ['الموجودات الثابتة'],
        'recalc.prepaid' => ['مدفوعة مقدماً', 'عامة'],
        'recalc.ecl' => ['الذمم المدينة'],
        'recalc.payroll' => ['المصاريف العمومية', 'النقدية لدى البنوك', 'عامة'],
        'recalc.loans' => ['القروض'],
        'paper.sales-cutoff' => ['الإيرادات', 'الذمم المدينة'],
        'paper.bank-confirmations' => ['النقدية لدى البنوك'],
        'paper.customer-confirmations' => ['الذمم المدينة'],
        'paper.supplier-confirmations' => ['الذمم الدائنة'],
        'paper.inventory' => ['المخزون'],
        'paper.ppe-additions' => ['الموجودات الثابتة'],
        'paper.ppe-movement' => ['الموجودات الثابتة'],
        'paper.depreciation-analytics' => ['الموجودات الثابتة'],
        'paper.payroll-analytics' => ['المصاريف العمومية'],
        'paper.investment-property' => ['الاستثمارات'],
        'paper.equity-method' => ['الاستثمارات'],
        'paper.prepaid-expenses' => ['مدفوعة مقدماً'],
        'paper.equity' => ['عامة', 'القوائم المالية'],
        'paper.loans' => ['القروض'],
        'paper.unrecorded-liabilities-a' => ['مصاريف مستحقة', 'الذمم الدائنة', 'الالتزامات'],
        'paper.unrecorded-liabilities-b' => ['مصاريف مستحقة', 'الذمم الدائنة', 'الالتزامات'],
    ],
];
