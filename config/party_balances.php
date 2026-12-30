<?php

/*
 * The customers' and suppliers' analyses (2026-12-21, the accountant: a customers' account in credit, or a suppliers' in
 * debit, nets customers or suppliers of both sides; the analysis per party says which, and each is reclassified on its own,
 * never the account's total). PartyBalances reads it.
 *
 * Per kind:
 * - main_classes: the trial balance's classes of the control accounts (contra accounts, an allowance, are left out);
 * - natural: the side of a normal balance; lines: where a party's balance is presented, by its side and whether it is a
 *   related party (natural / opposite / related_debit / related_credit);
 * - section: the requests' section the analysis is asked and looked for in; words: a request's title that holds one;
 * - request: the request created when the account is on its other side and no analysis was uploaded.
 */
return [
    'kinds' => [
        'receivables' => [
            'main_classes' => ['الذمم المدينة التجارية'],
            'natural'      => 'debit',
            'lines'        => [
                'natural'        => 'sofp.trade_receivables',
                'opposite'       => 'sofp.contract_liabilities',          // a customer in credit: an advance from a customer
                'related_debit'  => 'sofp.due_from_related_parties',
                'related_credit' => 'sofp.due_to_related_parties',
            ],
            'section' => 'الذمم المدينة (مدينون تجاريون)',
            'words'   => ['تحليل', 'بيان تفصيلي', 'كشف', 'أعمار', 'اعمار', 'أرصدة العملاء', 'ارصدة العملاء'],
            'request' => 'نرجو تقديم تحليل تفصيلي لأرصدة العملاء في {end} (اسم كل عميل ورصيده مدينًا أو دائنًا) لتحديد العملاء ذوي الأرصدة الدائنة',
        ],
        'payables' => [
            'main_classes' => ['الذمم الدائنة التجارية'],
            'natural'      => 'credit',
            'lines'        => [
                'natural'        => 'sofp.trade_payables',
                'opposite'       => 'sofp.prepayments_other_receivables', // a supplier in debit: an advance to a supplier
                'related_debit'  => 'sofp.due_from_related_parties',
                'related_credit' => 'sofp.due_to_related_parties',
            ],
            'section' => 'الذمم الدائنة (دائنون تجاريون)',
            'words'   => ['تحليل', 'بيان تفصيلي', 'كشف', 'أرصدة الموردين', 'ارصدة الموردين'],
            'request' => 'نرجو تقديم تحليل تفصيلي لأرصدة الموردين في {end} (اسم كل مورد ورصيده مدينًا أو دائنًا) لتحديد الموردين ذوي الأرصدة المدينة',
        ],
    ],

    // An analysis ties to the trial balance within this (the 5-riyal rounding rule, 2026-12-19).
    'tolerance' => 5.0,

    // The files read: spreadsheets (a PDF analysis is listed, not read: an Excel copy is asked for).
    'extensions' => ['xlsx', 'xls', 'csv'],
];
