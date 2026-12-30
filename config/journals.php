<?php

/*
 * The journal entries test (ISA 240.32(a), 2026-12-08): the journal read (a file, or the accounts' statements already read
 * for the samples), the entries with the characteristics of fraud (ISA 240.A44) chosen, each tested.
 * App\Services\Engagement\JournalTesting reads these.
 */
return [
    // The header's words (the first row that names an amount and two other columns is the header).
    'columns' => [
        'date' => '/^\s*(ال)?تاريخ|date/iu',
        'number' => '/رقم\s*(ال)?(قيد|سند|مستند)|القيد|السند|voucher|entry|jv|^\s*no\.?\s*$|المرجع|reference/iu',
        'account' => '/رقم\s*(ال)?حساب|كود\s*(ال)?حساب|^\s*(ال)?حساب\s*$|account\s*(no|code|number)?|^\s*code\s*$/iu',
        'account_name' => '/اسم\s*(ال)?حساب|account\s*name/iu',
        'description' => '/البيان|الوصف|الشرح|description|memo|narration|details/iu',
        'debit' => '/مدين|debit|dr\b/iu',
        'credit' => '/دائن|credit|cr\b/iu',
        'user' => '/المستخدم|بواسطة|أدخل|ادخل|المدخل|user|created\s*by|posted\s*by|entered/iu',
        'type' => '/نوع\s*(ال)?(قيد|سند)|المصدر|source|type/iu',
    ],

    // The most lines read (a larger journal: the first ones, said).
    'max_lines' => 60000,

    // How far the journal's debits may be from the trial balance's movements (%) and it still counts as complete.
    'tolerance_percent' => (float) env('JOURNALS_TOLERANCE_PERCENT', 2),

    // The criteria, each with its words; the parameters.
    'criteria' => ['after_period', 'period_end', 'weekend', 'round', 'large', 'keywords', 'no_description', 'rare_user', 'rare_account', 'manual'],
    'period_end_days' => 7,
    'weekend_days' => [5, 6],                 // Friday and Saturday (ISO: 5 = Friday, 6 = Saturday)
    'round_unit' => 1000,
    'round_minimum' => 10000,
    'keywords' => '/تسوي|تعديل|عكس|إلغاء|الغاء|تصحيح|إقفال|اقفال|مؤقت|adjust|revers|correct|clos|manual|يدوي/iu',
    'rare_user_share' => 0.02,
    'rare_account_entries' => 3,

    // The selection: every entry with this score or more (each criterion one point; after the period and large always), the most.
    'select_score' => 2,
    'select_max' => 30,
    'select_min' => 10,
];
