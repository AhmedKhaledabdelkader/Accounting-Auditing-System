<?php

/*
 * The office's statutory letters and forms (الخطابات النظامية): Word templates in resources/templates/documents/letters, made
 * from the firm's own files; `${…}` marks what the system fills (the office, the client, the period, a party and its balance).
 *
 * - group: when it is used: 'engagement' (before the work), 'requests' (sent with the client's requests), 'counts' (the
 *   year-end counts), 'completion' (before the statements are approved and the report signed).
 * - per: one copy per party, filled with its name and balance from the classified trial balance (a page each): customers,
 *   suppliers, related_parties, employees, banks. Without a trial balance the form stays blank.
 * - request: also a document request when the checklist is applied, in the section below (the client downloads it filled,
 *   signs and stamps it, and uploads it back). 'when' limits it: 'llc' (a company, not a sole proprietorship).
 * - when: shown only then: 'llc', 'losses_half_capital' (accumulated losses reach half the capital), 'disclaimer' (the
 *   opinion is a disclaimer), 'dormant' (no revenue and no bank in the trial balance).
 */
return [
    'section' => 'الخطابات والنماذج النظامية',
    'max_parties' => 40,

    'groups' => ['engagement', 'requests', 'counts', 'completion'],

    'letters' => [
        'engagement_smes' => ['title' => 'خطاب الارتباط (المنشآت الصغيرة والمتوسطة)', 'group' => 'engagement'],
        'engagement_full' => ['title' => 'خطاب الارتباط (المعايير الدولية الكاملة)', 'group' => 'engagement'],
        'engagement_terms' => ['title' => 'الملحق (1): الشروط العامة للأعمال', 'group' => 'engagement'],
        'appointment' => ['title' => 'قرار التعيين', 'group' => 'engagement', 'request' => true, 'when' => 'llc'],
        'owner_authorization' => ['title' => 'خطاب تفويض بتمثيل الشركة المالكة في تعيين مراجع الحسابات', 'group' => 'engagement', 'when' => 'llc'],

        'audit_requirements' => ['title' => 'خطاب متطلبات المراجعة', 'group' => 'requests'],
        'bank_confirmation' => ['title' => 'طلب مصادقة البنك', 'group' => 'requests', 'per' => 'banks', 'request' => true],
        'customer_confirmation' => ['title' => 'مصادقات العملاء (الذمم المدينة)', 'group' => 'requests', 'per' => 'customers', 'request' => true],
        'supplier_confirmation' => ['title' => 'مصادقات الموردين (الذمم الدائنة)', 'group' => 'requests', 'per' => 'suppliers', 'request' => true],
        'rp_confirmation' => ['title' => 'مصادقات الأطراف ذات العلاقة', 'group' => 'requests', 'per' => 'related_parties', 'request' => true],
        'employee_confirmation' => ['title' => 'مصادقات أرصدة الموظفين (العهد والسلف)', 'group' => 'requests', 'per' => 'employees', 'request' => true],
        'related_parties_list' => ['title' => 'بيان بالأطراف ذات العلاقة', 'group' => 'requests', 'request' => true],
        'capital_confirmation' => ['title' => 'مصادقة الشركاء على حصصهم في رأس المال', 'group' => 'requests', 'request' => true, 'when' => 'llc'],
        'lawyer' => ['title' => 'إقرار الموقف القانوني (خطاب المحامي)', 'group' => 'requests', 'request' => true],
        'signatures' => ['title' => 'إقرار نماذج التوقيعات', 'group' => 'requests', 'request' => true],
        'qawaem_authorization' => ['title' => 'إقرار وتفويض الإيداع عبر منصة قوائم', 'group' => 'requests', 'request' => true],
        'no_cash_bank' => ['title' => 'إقرار بعدم وجود صندوق / بنك', 'group' => 'requests'],
        'dormant_declaration' => ['title' => 'إفادة بعدم ممارسة أي نشاط وعدم وجود حسابات بنكية', 'group' => 'requests', 'when' => 'dormant'],

        'cash_count' => ['title' => 'محضر جرد الصندوق', 'group' => 'counts', 'request' => true],
        'inventory_count' => ['title' => 'محضر جرد المخزون', 'group' => 'counts'],

        'partners_support' => ['title' => 'قرار الشركاء باستمرار ودعم الشركة', 'group' => 'completion', 'when' => 'losses_half_capital'],
        'dividends_resolution' => ['title' => 'محضر اجتماع الشركاء (اعتماد القوائم وتوزيع الأرباح)', 'group' => 'completion', 'when' => 'llc'],
        'disclaimer_letter' => ['title' => 'إفادة الإدارة بالسجلات والمستندات غير المتوافرة', 'group' => 'completion', 'when' => 'disclaimer'],
        'fs_delivery' => ['title' => 'إشعار تسليم القوائم المالية', 'group' => 'completion'],
    ],
];
