<?php

/*
 * The recalculation papers (إعادة احتساب): the client fills what only the client has (dates, wages, costs, balances per the
 * books) and the system recalculates and compares with the books. Methods: App\Services\WorkingPapers\Recalculations.
 * Each has its own request when the checklist is applied (the blank form is made from the definition).
 */
return [
    'section' => 'إعادة الاحتساب (يملؤها العميل ويرجعها)',
    // key => the request's title.
    'papers' => [
        'eosb' => 'إعادة احتساب مخصص نهاية الخدمة للموظفين',
        'depreciation' => 'إعادة احتساب الإهلاك وصافي قيمة الأصول الثابتة',
        'prepaid' => 'إعادة احتساب المصروفات المدفوعة مقدماً (عقود الإيجار والتأمين وغيرها)',
        'ecl' => 'إعادة احتساب مخصص الديون المشكوك في تحصيلها (بأعمار الديون)',
        'payroll' => 'مطابقة الرواتب مع السداد وكشف حساب البنك',
        'loans' => 'إعادة احتساب القروض وتكلفة التمويل والجزء المتداول',
    ],

    // End-of-service benefit (Saudi Labour Law arts. 84–85): half a month's wage a year for the first five years, a month's
    // after; the wage is the basic plus allowances. «five_years» is the five years in days over 365 (1826 / 365), as the firm's
    // own recalculation sheets count the boundary. A resignation is paid a share by length of service (art. 85).
    'eosb' => [
        'five_years' => 1826 / 365,
        'resignation' => [[2, 0.0], [5, 1 / 3], [10, 2 / 3], [PHP_INT_MAX, 1.0]],   // [up to (years), share]
    ],

    // Receivables allowance by age: the rate of each age band, to the accountant's judgement (editable in the paper's header).
    'ecl' => [
        'bands' => ['current' => ['غير مستحقة', 0.005], 'd90' => ['حتى 90 يوماً', 0.02], 'd180' => ['91 – 180 يوماً', 0.10], 'd365' => ['181 – 365 يوماً', 0.25], 'over' => ['أكثر من 365 يوماً', 0.50]],
    ],

    // The loans' finance cost is estimated on the average balance: a difference from the books within this share of it isn't a finding.
    'loans' => ['finance_margin' => 0.05],

    // Differences below 2 riyals are rounding (the accountant's rule): a difference above this is one.
    'tolerance' => 1.995,

    /*
     * 2026-12-19: each recalculation explained to the accountant («إعادة الاحتساب» in the client's requests), and the requests it is
     * prepared from (RecalcGuide; PaperMaker reads only these). A need is one request of the client's list: found by `match`
     * (words of its title, any of them, compared without diacritics and hamza forms); `main` ones are what the recalculation
     * stands on, the others complete it.
     * 2026-12-20 (the accountant: «خليها كلها اختياري»): every need is optional; `main` only marks the file that gives most of the
     * paper (read first). A recalculation is prepared from whatever is uploaded: the files' rows merged by employee, asset, contract or
     * customer (one fills the columns another lacks), what none gives left empty and said in the notes. `why` says what is taken from it. Since 2026-12-19 the checklist has a section of its
     * own for them ('checklist_section', the last of config/audit_requirements.php): when a client's list has no request for a
     * need, the line of that section its words find is the one added («إضافة الطلب للعميل»), numbered as in the checklist.
     */
    'checklist_section' => 'إعادة الاحتساب',

    /*
     * What the AI is told, beyond the general rules, when it reads a client's documents into a recalculation (2026-12-21, the demo's
     * full cycle: an asset sold within the year was copied with its disposal left empty, so the paper kept its net book value).
     */
    'read_rules' => [
        'loans' => 'One row for each loan, financing or facility, never one for each instalment: name is the lender and the contract number. '
            .'The balances are of the principal only, without unearned profit. In an instalment schedule: opening is the principal balance printed on the last '
            .'instalment on or before the first day of the period, confirmed the one printed on the last instalment on or before its last day, after12 the '
            .'one printed on the last instalment on or before the date 12 months after it (0 when the last instalment falls before that date). A bank\'s confirmation gives confirmed. drawn and repaid only when the '
            .'document prints the year\'s total: never add instalments up. last_paid: the last date profit was paid on or before the end of the period. '
            .'repayment: «أقساط» or «دفعة واحدة» (one payment at the end). rate as the document prints it (5% or 0.05); a floating rate (SAIBOR + a margin) is null unless the all-in rate is '
            .'printed: say it in notes. An amount given only with its profit in it (gross) is null: say it in notes. Leases are not loans.',
        'depreciation' => 'An asset the document shows as sold, scrapped or written off within the period stays a row: its cost in cost (or in '
            .'additions if bought within the period) and the same cost in disposals; opening is its accumulated depreciation at the start of the '
            .'period; disposal_dep the accumulated depreciation removed with it, as the document shows it (else null). An asset bought within the '
            .'period: its cost in additions, cost null. A rate as the document prints it (10% or 0.10).',
    ],

    'guide' => [
        'loans' => [
            'what' => 'يعيد احتساب رصيد كل قرض في نهاية الفترة، وتكلفة التمويل للسنة، والربح المستحق غير المدفوع، والجزء المتداول وغير المتداول، ويقارن الأرصدة بالقروض في ميزان المراجعة وتكلفة التمويل بفوائد القروض فيه.',
            'how' => 'الرصيد آخر المدة = رصيد أول المدة + المسحوب − المسدد من الأصل (أو الرصيد حسب الجدول أو المصادقة إن لم يُعرف المسدد). تكلفة التمويل = متوسط الرصيد × المعدل السنوي × أيام القرض في السنة ÷ 365، وهي تقديرية. الربح المستحق = الرصيد × المعدل × الأيام من آخر سداد ÷ 365. الجزء المتداول = الرصيد − الرصيد حسب الجدول بعد 12 شهرًا؛ وإن لم يُعرف فبافتراض أقساط متساوية على المدة المتبقية. الأرصدة أصل القرض دون الأرباح المؤجلة.',
            'needs' => [
                ['key' => 'schedule', 'main' => true, 'match' => ['جدول القروض لإعادة الاحتساب', 'القروض القائمة'],
                    'why' => 'منه يُنقل كل قرض: تاريخ البدء وآخر قسط والمعدل، ورصيد الأصل أول المدة وآخرها وبعد 12 شهرًا. هو أساس إعادة الاحتساب.'],
                ['key' => 'contracts', 'main' => false, 'match' => ['اتفاقيات القروض', 'عقود القروض والتمويل'],
                    'why' => 'تُكمل المعدل والتواريخ وطريقة السداد إن نقصت من الجدول.'],
                ['key' => 'confirmation', 'main' => false, 'match' => ['مصادقات البنوك على القروض'],
                    'why' => 'رصيد القرض لدى البنك في نهاية الفترة، لمطابقته مع الرصيد المعاد احتسابه.'],
            ],
        ],
        'eosb' => [
            'what' => 'يعيد احتساب مكافأة نهاية الخدمة لكل موظف حسب نظام العمل السعودي، ويقارن المجموع بمخصص نهاية الخدمة في ميزان المراجعة.',
            'how' => 'نصف راتب شهر عن كل سنة من السنوات الخمس الأولى، وراتب شهر عن كل سنة بعدها؛ والراتب هو الأساسي مع كل البدلات. في الاستقالة يُستحق: لا شيء قبل سنتين، والثلث من سنتين إلى خمس، والثلثان من خمس إلى عشر، والمكافأة كاملة بعد عشر سنوات (المادتان 84 و85). تُحسب المدة حتى تاريخ انتهاء الخدمة، أو حتى نهاية الفترة لمن لا يزال على رأس العمل.',
            'needs' => [
                ['key' => 'employees', 'main' => true, 'match' => ['لاحتساب مكافأة نهاية الخدمة'],
                    'why' => 'منه تُنقل بيانات كل موظف: تاريخ التعيين وتاريخ انتهاء الخدمة والراتب الأساسي والبدلات وسبب الانتهاء، والمخصص المسجل له. هو أساس إعادة الاحتساب.'],
                ['key' => 'provisions', 'main' => false, 'match' => ['بيان تفصيلي بالمخصصات', 'حركة مخصص مكافأة نهاية الخدمة'],
                    'why' => 'رصيد المخصص يؤخذ من ميزان المراجعة. حركة المخصص (المكوَّن والمدفوع) للمقارنة فقط.'],
                ['key' => 'gosi', 'main' => false, 'match' => ['التأمينات الاجتماعية'],
                    'why' => 'طباعة الأجور من التأمينات، تُطلب فقط إن نقصت الرواتب أو تواريخ الالتحاق من بيان الموظفين.'],
                ['key' => 'wages', 'main' => false, 'match' => ['مصروف الأجور والرواتب', 'كشوف الرواتب الشهرية'],
                    'why' => 'يُكمل الأساسي والبدلات إن نقصت من بيان الموظفين.'],
                ['key' => 'study', 'main' => false, 'match' => ['دراسة للمخصص المكون', 'دراسة الشركة لاحتساب المخصص'],
                    'why' => 'دراسة الشركة لتكوين المخصص، لمقارنة طريقتها بإعادة الاحتساب فقط.'],
            ],
        ],
        'depreciation' => [
            'what' => 'يعيد احتساب إهلاك السنة ومجمع الإهلاك وصافي قيمة كل أصل، ويقارن الصافي بالأصول الثابتة في ميزان المراجعة.',
            'how' => 'إهلاك العام = (التكلفة + الإضافات − الاستبعادات) × نسبة الإهلاك × الأيام من تاريخ الشراء حتى نهاية الفترة ÷ 365، مطروحًا منه مجمع الإهلاك أول المدة، ودون أن يتجاوز مجمع الإهلاك التكلفة. مجمع آخر المدة = أول المدة + إهلاك العام − مجمع إهلاك الاستبعادات، والصافي = التكلفة − مجمع آخر المدة.',
            'needs' => [
                ['key' => 'register', 'main' => true, 'match' => ['سجل الأصول الثابتة'],
                    'why' => 'منه يُنقل كل أصل: التكلفة والإضافات والاستبعادات وتاريخ الشراء ونسبة الإهلاك ومجمع الإهلاك أول المدة والصافي حسب الدفاتر.'],
                ['key' => 'policy', 'main' => false, 'match' => ['سياسة الاستهلاك', 'سياسة الإهلاك', 'نسب الإهلاك المعتمدة'],
                    'why' => 'تُطلب فقط إن لم تكن نسب الإهلاك في سجل الأصول.'],
                ['key' => 'additions', 'main' => false, 'match' => ['اكبر اضافات الاصول الثابته', 'فواتير أكبر إضافات الأصول الثابتة'],
                    'why' => 'تواريخ الإضافات وتكلفتها في السجل تكفي. الفواتير لاختبار المستندات، لا لإعادة الاحتساب.'],
                ['key' => 'fully', 'main' => false, 'match' => ['المهلكه دفتريا', 'المهلكة بالكامل'],
                    'why' => 'إعادة الاحتساب لا تجعل مجمع الإهلاك يتجاوز التكلفة، فالأصول المهلكة بالكامل تظهر من السجل نفسه.'],
            ],
        ],
        'prepaid' => [
            'what' => 'يعيد احتساب رصيد كل مصروف مدفوع مقدمًا في نهاية الفترة من مدة عقده، ويقارن المجموع بالمصروفات المدفوعة مقدمًا في ميزان المراجعة.',
            'how' => 'الرصيد آخر المدة = قيمة العقد × الأيام المتبقية بعد نهاية الفترة ÷ أيام العقد. المصروف المحمَّل على العام = الرصيد أول المدة + الدفعات خلال العام − الرصيد آخر المدة.',
            'needs' => [
                ['key' => 'analysis', 'main' => true, 'match' => ['بالمصاريف المدفوعه مقدما', 'بيان المصروفات المدفوعة مقدماً لإعادة الاحتساب'],
                    'why' => 'كل بند مدفوع مقدمًا ورصيده حسب الدفاتر، والمدفوع منه من العام السابق والدفعات خلال العام.'],
                ['key' => 'contracts', 'main' => false, 'match' => ['عقود المصروفات المدفوعه مقدما'],
                    'why' => 'تُطلب فقط إن خلا البيان من تاريخ بداية العقد ونهايته وقيمته.'],
                ['key' => 'other_contracts', 'main' => false, 'match' => ['صور من العقود والاتفاقيات'],
                    'why' => 'عقود الإيجار والتأمين، فقط إن خلا البيان من تواريخها.'],
            ],
        ],
        'ecl' => [
            'what' => 'يعيد احتساب مخصص الديون المشكوك في تحصيلها من أعمار الديون، ويقارن المجموع بالمخصص في ميزان المراجعة.',
            'how' => 'رصيد كل عميل موزعًا على فترات الاستحقاق، وكل فترة × نسبتها: :bands. ويُضاف المخصص المحدد لعميل بعينه إن وُجد. النسب تقدير المراجع، وتُعدَّل في رأس الورقة.',
            'needs' => [
                ['key' => 'ageing', 'main' => true, 'match' => ['اعمار الديون', 'أعمار الذمم المدينة'],
                    'why' => 'رصيد كل عميل موزعًا على فترات الاستحقاق: عليها تُطبَّق نسب المخصص.'],
                ['key' => 'analysis', 'main' => false, 'match' => ['(تحليل) للذمم المدينه', 'المخصص المسجل لكل عميل'],
                    'why' => 'إجمالي المخصص يؤخذ من ميزان المراجعة. المخصص لكل عميل لفرق كل عميل فقط.'],
                ['key' => 'policy', 'main' => false, 'match' => ['تكوين انخفاض للذمم المدينه', 'سياسة الإدارة في تكوين المخصص'],
                    'why' => 'النسب تقدير المراجع وتُعدَّل في رأس الورقة. سياسة الإدارة للمقارنة فقط.'],
            ],
        ],
        'payroll' => [
            'what' => 'يطابق صافي راتب كل موظف في كشف الرواتب مع المسدد له في ملف السداد، ومع المخصوم فعلًا من كشف حساب البنك.',
            'how' => 'فرقان لكل موظف: كشف الرواتب − ملف السداد، وملف السداد − كشف البنك. لا يُقارن برصيد في ميزان المراجعة.',
            'needs' => [
                ['key' => 'payroll', 'main' => true, 'match' => ['مصروف الأجور والرواتب', 'كشوف الرواتب الشهرية'],
                    'why' => 'صافي راتب كل موظف حسب كشف الرواتب.'],
                ['key' => 'payments', 'main' => false, 'match' => ['ملفات سداد الرواتب'],
                    'why' => 'المبلغ المحوَّل لكل موظف (ملف حماية الأجور). المطابقة الأساسية بين مسير الرواتب وكشف البنك.'],
                ['key' => 'bank', 'main' => true, 'match' => ['كشف حساب البنوك', 'التي صرفت منها الرواتب'],
                    'why' => 'المبالغ المخصومة فعلًا من البنك: تُطابق مع ملف السداد.'],
                ['key' => 'gosi', 'main' => false, 'match' => ['التأمينات الاجتماعية'],
                    'why' => 'الأجور المسجلة في التأمينات، للمقارنة بكشف الرواتب.'],
            ],
        ],
    ],
];
