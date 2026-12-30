<?php

/*
 * The audit program (برنامج المراجعة): the procedures of each area of the audit, as the procedures tab of each working paper
 * (on the pattern of the firm's audit software: an area per paper, its procedures, the assertion each answers, done / not
 * applicable / an exception, the reference to the work done, a note, then the area's conclusion and the preparer's and
 * reviewer's sign-off). Step 14 of the work on a client (App\Services\Audit\AuditProcedures).
 *
 * An area: its paper code, its title, the statement lines whose balance it audits (to show the balance and whether it is at or
 * above the performance materiality), and its procedures. A procedure: [text, assertions, type]. Its key («01», «02» …) is
 * what the accountant's answers are kept under: add new procedures at the END of an area, never renumber one.
 *
 * An area also names what it rests on: `requirements` (the documents asked of the client, config/audit_requirements.php: a
 * section, or «section::word» for that section's requests whose title holds the word), `papers` (the working papers and the
 * recalculations the client fills: the request's `paper` key), `standards` (the ISAs it applies) and `framework` (the IFRS for
 * SMEs sections of the balances it audits).
 *
 * Types: general (planning and completion), analytical (analytical procedures), control (tests of controls), detail (tests of
 * details), sample (a test of details on a sample: the page links it to step 13).
 * Assertions (ISA 315): existence, occurrence, completeness, accuracy, valuation, rights (rights and obligations), cutoff,
 * classification, presentation (presentation and disclosure).
 */
return [
    // 2026-12-13 (خطة 9/10): `waiting_docs` (green: the auditor moves on, the area isn't signed until it's answered) and
    // `alternative` (yellow, like `na`: a written reason and a higher role's approval, in the exceptions register).
    'statuses' => ['pending', 'done', 'exception', 'na', 'waiting_docs', 'alternative'],
    'types' => ['general', 'analytical', 'control', 'detail', 'sample'],
    // خطة 9/10 (البند 5): the entity's profile adapts the program's depth, never dropping a professional requirement.
    // A small entity with no reliance on controls: the tests of controls are optional (ISA 330: substantive work only).
    // The type flags the areas likely not applicable (still closed only with a written reason, as an exception).
    'profile' => [
        'sizes' => ['small', 'medium', 'large'],
        'types' => ['trading', 'services', 'manufacturing', 'contracting', 'nonprofit', 'holding'],
        'na_hint' => ['services' => ['inventory'], 'holding' => ['inventory', 'cost_of_revenue'], 'nonprofit' => ['zakat']],
    ],
    'assertions' => ['existence', 'occurrence', 'completeness', 'accuracy', 'valuation', 'rights', 'cutoff', 'classification', 'presentation'],

    'areas' => [
        'acceptance' => ['code' => '1000', 'title' => 'قبول التكليف والاستمرار فيه', 'lines' => [], 'requirements' => ['عامة::السجل التجاري', 'عامة::عقد تأسيس', 'عامة::هويات'], 'papers' => [],
            'standards' => ['ISA 210', 'ISA 220', 'ISQM 1', 'IESBA'], 'framework' => [],
            'procedures' => [
            '01' => ['التحقق من استقلال المكتب وجميع أعضاء فريق المراجعة عن المنشأة والحصول على إقرارات الاستقلال الموقعة', ['presentation'], 'general'],
            '02' => ['تقييم نزاهة الملاك والإدارة والمخاطر المرتبطة بقبول التكليف أو الاستمرار فيه', [], 'general'],
            '03' => ['التحقق من توفر الكفاءة والوقت والموارد اللازمة لدى المكتب لتنفيذ التكليف', [], 'general'],
            '04' => ['التواصل مع المراجع السابق (في حالة التكليف الأول) والحصول على رده قبل قبول التكليف', [], 'general'],
            '05' => ['إعداد خطاب الارتباط وتوقيعه من الإدارة متضمنًا نطاق المراجعة ومسؤوليات الطرفين والأتعاب', [], 'general'],
            '06' => ['التحقق من صحة السجل التجاري وعقد التأسيس وتاريخ انتهاء السجل وبيانات الشركاء ورأس المال', ['rights', 'presentation'], 'general'],
        ]],
        'planning' => ['code' => '2000', 'title' => 'التخطيط وفهم المنشأة وبيئتها', 'lines' => [], 'requirements' => ['القوائم المالية', 'مستندات إعداد القوائم المالية', 'عامة::الهيكل', 'عامة::خطة العمل', 'عامة::الموازنة', 'عامة::العقود والاتفاقيات'], 'papers' => [],
            'standards' => ['ISA 300', 'ISA 315', 'ISA 320', 'ISA 510', 'ISA 520'], 'framework' => ['القسم 3', 'القسم 10'],
            'procedures' => [
            '01' => ['الحصول على فهم لطبيعة نشاط المنشأة وهيكل ملكيتها وإدارتها والإطار النظامي الذي تعمل فيه', [], 'general'],
            '02' => ['الحصول على فهم للسياسات المحاسبية المطبقة ومدى ملاءمتها للمعيار الدولي للتقرير المالي للمنشآت الصغيرة ومتوسطة الحجم', ['presentation'], 'general'],
            '03' => ['تنفيذ الإجراءات التحليلية الأولية بمقارنة أرصدة السنة الحالية بالسنة السابقة وتحديد التغيرات غير المعتادة', [], 'analytical'],
            '04' => ['احتساب الأهمية النسبية الكلية وأهمية الأداء وتوثيق أساس اختيارها (ورقة 2003)', [], 'general'],
            '05' => ['تحديد الأطراف ذات العلاقة وطبيعة المعاملات معها', ['completeness', 'presentation'], 'general'],
            '06' => ['مناقشة فريق المراجعة حول قابلية القوائم المالية للتحريف الجوهري بما في ذلك الغش', [], 'general'],
            '07' => ['إعداد الاستراتيجية العامة وخطة المراجعة وتوزيع المهام والجدول الزمني', [], 'general'],
            '08' => ['مطابقة الأرصدة الافتتاحية مع القوائم المالية المراجعة للسنة السابقة', ['existence', 'accuracy'], 'detail'],
        ]],
        'risk' => ['code' => '3000', 'title' => 'تقييم المخاطر والرقابة الداخلية', 'lines' => [], 'requirements' => ['عامة::اللوائح', 'عامة::الدورة المستندية', 'عامة::محاضر'], 'papers' => [],
            'standards' => ['ISA 240', 'ISA 315', 'ISA 330', 'ISA 265'], 'framework' => [],
            'procedures' => [
            '01' => ['الحصول على فهم لنظام الرقابة الداخلية ودورات العمل الرئيسية (المبيعات والتحصيل، المشتريات والسداد، الرواتب، المخزون)', [], 'general'],
            '02' => ['تقييم بيئة الرقابة ونظام المعلومات المحاسبي والصلاحيات وفصل المهام', [], 'control'],
            '03' => ['تقييم مخاطر التحريف الجوهري على مستوى القوائم المالية وعلى مستوى الإثباتات لكل بند هام', [], 'general'],
            '04' => ['الاستفسار من الإدارة عن مخاطر الغش وأي حالات غش فعلية أو مشتبه بها', ['occurrence'], 'general'],
            '05' => ['اختبار قيود اليومية اليدوية وقيود نهاية الفترة غير المعتادة لمخاطر تجاوز الإدارة للرقابة', ['occurrence', 'accuracy'], 'detail'],
            '06' => ['تقييم مخاطر الاعتراف بالإيراد بوصفها مخاطر هامة ما لم يثبت خلاف ذلك', ['occurrence', 'cutoff'], 'general'],
            '07' => ['توثيق الاستجابة المخططة لكل خطر مقيّم (طبيعة الإجراءات وتوقيتها ومداها)', [], 'general'],
        ]],
        'cash' => ['code' => '5100', 'title' => 'النقد وما في حكمه', 'lines' => ['sofp.cash', 'sofp.bank_overdraft'], 'requirements' => ['النقدية لدى البنوك'], 'papers' => ['bank-confirmations'],
            'standards' => ['ISA 500', 'ISA 505'], 'framework' => ['القسم 7', 'القسم 11'],
            'procedures' => [
            '01' => ['الحصول على بيان تفصيلي بأرصدة الصناديق والبنوك في نهاية الفترة ومطابقة إجماليه مع ميزان المراجعة', ['completeness', 'accuracy'], 'detail'],
            '02' => ['حضور جرد الصندوق في نهاية الفترة أو الحصول على محضر الجرد المعتمد ومطابقته مع الرصيد الدفتري', ['existence'], 'detail'],
            '03' => ['إرسال مصادقات بنكية لجميع البنوك التي تتعامل معها المنشأة (بما فيها الحسابات المقفلة خلال السنة) ومتابعة الردود', ['existence', 'rights', 'completeness'], 'detail'],
            '04' => ['مطابقة أرصدة البنوك الدفترية مع كشوف الحساب البنكية في نهاية الفترة', ['existence', 'accuracy'], 'detail'],
            '05' => ['فحص التسويات البنكية وتتبع البنود المعلقة (شيكات لم تقدم وإيداعات لم تحصل) إلى كشوف الحساب اللاحقة', ['existence', 'cutoff'], 'detail'],
            '06' => ['التحقق من التحويلات بين الحسابات البنكية قرب نهاية الفترة', ['cutoff'], 'detail'],
            '07' => ['التحقق من وجود قيود على النقد (ودائع مرهونة أو محجوزة) وخطابات الضمان والإفصاح عنها', ['rights', 'presentation'], 'detail'],
            '08' => ['التحقق من تبويب السحب على المكشوف ضمن المطلوبات المتداولة والإفصاح الملائم', ['classification', 'presentation'], 'detail'],
        ]],
        'receivables' => ['code' => '5200', 'title' => 'الذمم المدينة التجارية', 'lines' => ['sofp.trade_receivables', 'sofp.contract_assets'], 'requirements' => ['الذمم المدينة (مدينون تجاريون)'], 'papers' => ['customer-confirmations', 'recalc-ecl'],
            'standards' => ['ISA 505', 'ISA 530', 'ISA 540'], 'framework' => ['القسم 11', 'القسم 23'],
            'procedures' => [
            '01' => ['الحصول على كشف تحليلي بأرصدة العملاء ومطابقة إجماليه مع ميزان المراجعة ودفتر الأستاذ', ['completeness', 'accuracy'], 'detail'],
            '02' => ['تنفيذ إجراءات تحليلية (معدل الدوران، متوسط فترة التحصيل) ومقارنتها بالسنة السابقة', ['valuation'], 'analytical'],
            '03' => ['اختيار عينة من أرصدة العملاء وإرسال مصادقات مباشرة ومتابعة الردود وتسوية الفروق', ['existence', 'rights', 'accuracy'], 'sample'],
            '04' => ['تنفيذ إجراءات بديلة للمصادقات التي لم يرد عليها (التحصيلات اللاحقة، الفواتير وسندات التسليم)', ['existence'], 'detail'],
            '05' => ['فحص التحصيلات اللاحقة لتاريخ القوائم المالية', ['existence', 'valuation'], 'detail'],
            '06' => ['فحص تقرير أعمار الديون والتحقق من كفاية مخصص الانخفاض في قيمة الذمم المدينة (الخسائر الائتمانية)', ['valuation'], 'detail'],
            '07' => ['التحقق من الديون المعدومة خلال السنة وصلاحيات اعتمادها', ['valuation', 'occurrence'], 'detail'],
            '08' => ['التحقق من الأرصدة الدائنة ضمن العملاء وإعادة تبويبها إن كانت جوهرية', ['classification'], 'detail'],
            '09' => ['التحقق من الإفصاح عن الذمم المدينة والمخصص وحركته في الإيضاحات', ['presentation'], 'detail'],
        ]],
        'prepayments' => ['code' => '5300', 'title' => 'المصروفات المدفوعة مقدمًا والأرصدة المدينة الأخرى', 'lines' => ['sofp.prepayments_other_receivables', 'sofp.other_assets'], 'requirements' => ['مصاريف مدفوعة مقدماً وأرصدة مدينة أخرى'], 'papers' => ['prepaid-expenses', 'recalc-prepaid'],
            'standards' => ['ISA 500'], 'framework' => ['القسم 11'],
            'procedures' => [
            '01' => ['الحصول على بيان تفصيلي بالمصروفات المدفوعة مقدمًا والأرصدة المدينة الأخرى ومطابقته مع ميزان المراجعة', ['completeness', 'accuracy'], 'detail'],
            '02' => ['فحص عقود المصروفات المدفوعة مقدمًا (الإيجارات، التأمين، الاشتراكات) وإعادة احتساب الجزء المقدم والمحمّل على الفترة', ['valuation', 'cutoff'], 'detail'],
            '03' => ['التحقق من سلف وعُهد الموظفين وتسويتها اللاحقة', ['existence', 'valuation'], 'detail'],
            '04' => ['التحقق من الدفعات المقدمة للموردين وتسويتها اللاحقة بالفواتير', ['existence', 'classification'], 'detail'],
            '05' => ['التحقق من التأمينات المستردة وخطابات الضمان', ['existence', 'rights'], 'detail'],
            '06' => ['تقييم قابلية استرداد الأرصدة القديمة والحاجة إلى مخصص', ['valuation'], 'detail'],
        ]],
        'related_parties' => ['code' => '5400', 'title' => 'الأطراف ذات العلاقة', 'lines' => ['sofp.due_from_related_parties', 'sofp.due_to_related_parties', 'sofp.due_to_related_parties_non_current', 'sofp.partners_current_liability'], 'requirements' => ['المعاملات مع أطراف ذات علاقة'], 'papers' => [],
            'standards' => ['ISA 550', 'ISA 505'], 'framework' => ['القسم 33'],
            'procedures' => [
            '01' => ['الحصول من الإدارة على قائمة بالأطراف ذات العلاقة وطبيعة العلاقة ومقارنتها بالسجل التجاري وعقد التأسيس', ['completeness'], 'general'],
            '02' => ['الحصول على كشوف حسابات الأطراف ذات العلاقة وتحليل حركة السنة (تمويل، مصروفات مدفوعة نيابة، مبيعات، مشتريات)', ['occurrence', 'completeness'], 'detail'],
            '03' => ['إرسال مصادقات على أرصدة الأطراف ذات العلاقة في نهاية الفترة', ['existence', 'rights'], 'detail'],
            '04' => ['التحقق من اعتماد المعاملات مع الأطراف ذات العلاقة ومدى تمامها بشروط السوق', ['occurrence', 'valuation'], 'detail'],
            '05' => ['البحث عن معاملات مع أطراف ذات علاقة غير مفصح عنها (محاضر الاجتماعات، العقود، المعاملات الكبيرة أو غير المعتادة)', ['completeness'], 'detail'],
            '06' => ['التحقق من تبويب الأرصدة (متداولة / غير متداولة) والإفصاح عن المعاملات والأرصدة ومكافآت الإدارة', ['classification', 'presentation'], 'detail'],
        ]],
        'inventory' => ['code' => '5500', 'title' => 'المخزون', 'lines' => ['sofp.inventory'], 'requirements' => ['المخزون'], 'papers' => ['inventory'],
            'standards' => ['ISA 501', 'ISA 530', 'ISA 540'], 'framework' => ['القسم 13'],
            'procedures' => [
            '01' => ['الحصول على قوائم الجرد الفعلي في نهاية الفترة ومطابقة إجماليها مع الرصيد الدفتري', ['existence', 'completeness'], 'detail'],
            '02' => ['حضور الجرد الفعلي وإجراء عد اختباري من الأرض إلى القوائم ومن القوائم إلى الأرض', ['existence', 'completeness'], 'sample'],
            '03' => ['فحص قطع المشتريات والمبيعات حول تاريخ الجرد (آخر وأول سندات الاستلام والتسليم)', ['cutoff'], 'detail'],
            '04' => ['اختبار تسعير عينة من أصناف المخزون بالرجوع إلى فواتير الشراء وطريقة التكلفة المتبعة', ['valuation', 'accuracy'], 'sample'],
            '05' => ['التحقق من صافي القيمة القابلة للتحقق ومن الأصناف الراكدة والتالفة وبطيئة الحركة وكفاية المخصص', ['valuation'], 'detail'],
            '06' => ['التحقق من البضاعة في الطريق والبضاعة لدى الغير أو المملوكة للغير', ['rights', 'existence'], 'detail'],
            '07' => ['تنفيذ إجراءات تحليلية (معدل دوران المخزون، هامش الربح) ومقارنتها بالسنة السابقة', ['valuation'], 'analytical'],
            '08' => ['التحقق من الإفصاح عن السياسة المحاسبية للمخزون ومكوناته ورهنه إن وجد', ['presentation'], 'detail'],
        ]],
        'ppe' => ['code' => '5600', 'title' => 'الممتلكات والمعدات والأصول غير الملموسة', 'lines' => ['sofp.ppe', 'sofp.intangible_assets', 'sofp.investment_property'], 'requirements' => ['الموجودات الثابتة', 'الأصول غير الملموسة'], 'papers' => ['ppe-additions', 'ppe-movement', 'depreciation-analytics', 'investment-property', 'recalc-depreciation'],
            'standards' => ['ISA 500', 'ISA 530', 'ISA 540'], 'framework' => ['القسم 16', 'القسم 17', 'القسم 18', 'القسم 27'],
            'procedures' => [
            '01' => ['الحصول على جدول حركة الممتلكات والمعدات (التكلفة والاستهلاك) ومطابقته مع ميزان المراجعة والأرصدة الافتتاحية', ['completeness', 'accuracy'], 'detail'],
            '02' => ['فحص عينة من الإضافات بالرجوع إلى الفواتير والعقود وأوامر الشراء والتحقق من رسملتها بشكل صحيح', ['existence', 'rights', 'valuation'], 'sample'],
            '03' => ['فحص الاستبعادات وإعادة احتساب الأرباح أو الخسائر الناتجة عنها', ['occurrence', 'accuracy'], 'detail'],
            '04' => ['التحقق من مستندات الملكية (صكوك العقارات، استمارات السيارات) والمعاينة الفعلية لعينة من الأصول', ['existence', 'rights'], 'detail'],
            '05' => ['إعادة احتساب مصروف الاستهلاك والإطفاء والتحقق من ملاءمة الأعمار الإنتاجية والنسب المستخدمة', ['valuation', 'accuracy'], 'detail'],
            '06' => ['التحقق من المشروعات تحت التنفيذ وعدم تأخر تحويلها إلى الأصول الجاهزة للاستخدام', ['classification', 'valuation'], 'detail'],
            '07' => ['تقييم وجود مؤشرات على الانخفاض في قيمة الأصول', ['valuation'], 'detail'],
            '08' => ['فحص حسابات الصيانة والإصلاح للتأكد من عدم وجود مصروفات رأسمالية محملة على المصروفات', ['completeness', 'classification'], 'detail'],
            '09' => ['التحقق من الأصول المرهونة والإفصاح عن جدول الحركة والسياسة المحاسبية', ['rights', 'presentation'], 'detail'],
        ]],
        'investments' => ['code' => '5700', 'title' => 'الاستثمارات والودائع', 'lines' => ['sofp.associates', 'sofp.fvoci_investments', 'sofp.amortised_cost_current', 'sofp.amortised_cost_non_current', 'sofp.murabaha_deposits'], 'requirements' => ['الاستثمارات'], 'papers' => ['equity-method'],
            'standards' => ['ISA 500', 'ISA 505', 'ISA 540'], 'framework' => ['القسم 11', 'القسم 12', 'القسم 14'],
            'procedures' => [
            '01' => ['الحصول على بيان بالاستثمارات وتكلفتها وقيمتها في نهاية الفترة ومطابقته مع ميزان المراجعة', ['completeness', 'accuracy'], 'detail'],
            '02' => ['الحصول على مصادقات من أمناء الحفظ والبنوك على الاستثمارات والودائع', ['existence', 'rights'], 'detail'],
            '03' => ['التحقق من تبويب الاستثمارات وأساس قياسها (التكلفة، القيمة العادلة، حقوق الملكية)', ['classification', 'valuation'], 'detail'],
            '04' => ['التحقق من الحصة في نتائج الشركات الزميلة بالرجوع إلى قوائمها المالية', ['valuation', 'accuracy'], 'detail'],
            '05' => ['التحقق من إيرادات الاستثمارات وعوائد الودائع واكتمال تسجيلها', ['completeness', 'occurrence'], 'detail'],
            '06' => ['التحقق من الاستثمارات المرهونة والإفصاح الملائم', ['rights', 'presentation'], 'detail'],
        ]],
        'payables' => ['code' => '6100', 'title' => 'الذمم الدائنة والمصروفات المستحقة والأرصدة الدائنة الأخرى', 'lines' => ['sofp.trade_payables', 'sofp.accruals_other_payables', 'sofp.contract_liabilities', 'sofp.dividends_payable', 'sofp.other_provisions'], 'requirements' => ['الذمم الدائنة (دائنون تجاريون)', 'مصاريف مستحقة وأرصدة دائنة أخرى', 'مخصصات'], 'papers' => ['supplier-confirmations', 'unrecorded-liabilities-a', 'unrecorded-liabilities-b'],
            'standards' => ['ISA 505', 'ISA 530', 'ISA 540'], 'framework' => ['القسم 11', 'القسم 21'],
            'procedures' => [
            '01' => ['الحصول على كشف تحليلي بأرصدة الموردين ومطابقة إجماليه مع ميزان المراجعة', ['completeness', 'accuracy'], 'detail'],
            '02' => ['إرسال مصادقات لعينة من الموردين (بما فيهم الموردون ذوو الأرصدة الصفرية والحركة الكبيرة) ومطابقة كشوف حساباتهم', ['completeness', 'existence'], 'sample'],
            '03' => ['البحث عن الالتزامات غير المسجلة بفحص المدفوعات والفواتير المستلمة بعد تاريخ القوائم المالية', ['completeness', 'cutoff'], 'detail'],
            '04' => ['فحص المصروفات المستحقة (الرواتب، الإيجارات، المرافق، الأتعاب) وإعادة احتسابها', ['completeness', 'valuation'], 'detail'],
            '05' => ['التحقق من الدفعات المقدمة من العملاء (التزامات العقود) وصحة تأجيل الإيراد', ['cutoff', 'classification'], 'detail'],
            '06' => ['التحقق من ضريبة القيمة المضافة المستحقة ومطابقتها مع الإقرارات الضريبية للفترة', ['accuracy', 'completeness'], 'detail'],
            '07' => ['التحقق من الأرصدة المدينة ضمن الموردين وإعادة تبويبها إن كانت جوهرية', ['classification'], 'detail'],
            '08' => ['التحقق من الإفصاح الملائم عن الذمم الدائنة والمستحقات', ['presentation'], 'detail'],
        ]],
        'loans' => ['code' => '6200', 'title' => 'القروض والتمويل والتزامات الإيجار', 'lines' => ['sofp.murabaha_loans_current', 'sofp.murabaha_loans_non_current', 'sofp.lease_liabilities_current', 'sofp.lease_liabilities_non_current'], 'requirements' => ['القروض', 'عامة::عقود القروض'], 'papers' => ['loans', 'recalc-loans'],
            'standards' => ['ISA 505'], 'framework' => ['القسم 11', 'القسم 20', 'القسم 25'],
            'procedures' => [
            '01' => ['الحصول على جدول بالقروض وعقود التمويل (الأصل، المسحوب، المسدد، الرصيد، الأقساط، الضمانات) ومطابقته مع ميزان المراجعة', ['completeness', 'accuracy'], 'detail'],
            '02' => ['الحصول على مصادقات من جهات التمويل على الأرصدة والشروط والضمانات', ['existence', 'completeness', 'rights'], 'detail'],
            '03' => ['فحص عقود التمويل الجديدة والسداد خلال السنة بالرجوع إلى كشوف البنوك', ['occurrence', 'accuracy'], 'detail'],
            '04' => ['إعادة احتساب تكاليف التمويل والمستحق منها في نهاية الفترة', ['accuracy', 'cutoff'], 'detail'],
            '05' => ['التحقق من تبويب الجزء المتداول وغير المتداول والالتزام بالتعهدات المالية (Covenants)', ['classification', 'presentation'], 'detail'],
            '06' => ['التحقق من التزامات عقود الإيجار وأصول حق الاستخدام وإعادة احتسابها', ['valuation', 'completeness'], 'detail'],
        ]],
        'employee_benefits' => ['code' => '6300', 'title' => 'مخصص مكافأة نهاية الخدمة والرواتب', 'lines' => ['sofp.employee_benefits'], 'requirements' => ['عامة::التأمينات', 'مصاريف مستحقة وأرصدة دائنة أخرى::مزايا العاملين'], 'papers' => ['payroll-analytics', 'recalc-eosb', 'recalc-payroll'],
            'standards' => ['ISA 500', 'ISA 530', 'ISA 540'], 'framework' => ['القسم 28'],
            'procedures' => [
            '01' => ['الحصول على كشف الموظفين (تاريخ التعيين، الراتب الأساسي، البدلات) ومطابقته مع سجلات الموارد البشرية والتأمينات الاجتماعية', ['existence', 'completeness'], 'detail'],
            '02' => ['إعادة احتساب مخصص مكافأة نهاية الخدمة وفق نظام العمل السعودي ومقارنته بالرصيد الدفتري (ورقة إعادة الاحتساب)', ['valuation', 'accuracy'], 'detail'],
            '03' => ['فحص حركة المخصص (المكون والمسدد خلال السنة) بالرجوع إلى مخالصات الموظفين المنتهية خدماتهم', ['occurrence', 'accuracy'], 'detail'],
            '04' => ['تنفيذ إجراءات تحليلية على الرواتب والأجور (متوسط الراتب، عدد الموظفين) ومطابقتها مع مسيرات الرواتب', ['occurrence', 'completeness'], 'analytical'],
            '05' => ['فحص عينة من مسيرات الرواتب والتحقق من الاعتماد والسداد (نظام حماية الأجور)', ['occurrence', 'accuracy'], 'sample'],
            '06' => ['التحقق من الإفصاح عن المخصص وحركته والافتراضات المستخدمة', ['presentation'], 'detail'],
        ]],
        'zakat' => ['code' => '6400', 'title' => 'الزكاة وضريبة الدخل', 'lines' => ['sofp.zakat_provision', 'sofp.income_tax_provision'], 'requirements' => ['عامة::الإقرارات الضريبية', 'عامة::شهادة زكاة'], 'papers' => [],
            'standards' => ['ISA 250', 'ISA 540'], 'framework' => ['القسم 29'],
            'procedures' => [
            '01' => ['إعادة احتساب الوعاء الزكوي ومخصص الزكاة للسنة (ورقة الزكاة) ومقارنته بالمسجل', ['valuation', 'accuracy'], 'detail'],
            '02' => ['التحقق من حركة مخصص الزكاة (الرصيد الافتتاحي، المكون، المسدد) بالرجوع إلى إيصالات السداد', ['completeness', 'accuracy'], 'detail'],
            '03' => ['التحقق من الموقف الزكوي والضريبي (الإقرارات المقدمة، الربوط، الشهادات، الاعتراضات)', ['completeness', 'presentation'], 'detail'],
            '04' => ['التحقق من ضريبة الدخل على حصة الشريك غير السعودي إن وجد وضريبة الاستقطاع', ['completeness', 'accuracy'], 'detail'],
            '05' => ['التحقق من قيد الزكاة في الدفاتر والإفصاح عنه في الإيضاحات', ['presentation', 'classification'], 'detail'],
        ]],
        'equity' => ['code' => '6500', 'title' => 'حقوق الملكية', 'lines' => ['sofp.share_capital', 'sofp.statutory_reserve', 'sofp.other_reserves', 'sofp.retained_earnings', 'sofp.partners_current_equity'], 'requirements' => ['عامة::عقد تأسيس'], 'papers' => ['equity'],
            'standards' => ['ISA 500'], 'framework' => ['القسم 6', 'القسم 22'],
            'procedures' => [
            '01' => ['مطابقة رأس المال مع السجل التجاري وعقد التأسيس وأي تعديلات خلال السنة', ['existence', 'rights', 'presentation'], 'detail'],
            '02' => ['التحقق من حركة حقوق الملكية (الأرباح المبقاة، التوزيعات، جاري الشركاء) بالرجوع إلى قرارات الشركاء', ['occurrence', 'accuracy'], 'detail'],
            '03' => ['التحقق من تكوين الاحتياطي النظامي وفق نظام الشركات وعقد التأسيس', ['valuation', 'presentation'], 'detail'],
            '04' => ['التحقق من التوزيعات المعلنة واعتمادها وسدادها', ['occurrence', 'completeness'], 'detail'],
            '05' => ['التحقق من الخسائر المتراكمة ونسبتها إلى رأس المال ومتطلبات نظام الشركات عند تجاوزها النصف', ['presentation'], 'detail'],
            '06' => ['التحقق من الإفصاح عن رأس المال والحصص والشركاء', ['presentation'], 'detail'],
        ]],
        'revenue' => ['code' => '7002', 'title' => 'المبيعات وإيرادات التشغيل', 'lines' => ['is.revenue', 'is.other_income'], 'requirements' => ['الإيرادات'], 'papers' => ['sales-cutoff'],
            'standards' => ['ISA 240', 'ISA 520', 'ISA 530'], 'framework' => ['القسم 23'],
            'procedures' => [
            '01' => ['الحصول على تحليل للإيرادات حسب النوع والشهر ومطابقته مع ميزان المراجعة وإقرارات ضريبة القيمة المضافة', ['completeness', 'accuracy'], 'detail'],
            '02' => ['تنفيذ إجراءات تحليلية (مقارنة شهرية وسنوية، هامش الربح، الإيراد إلى الأصول) وتفسير التغيرات الجوهرية', ['occurrence', 'completeness'], 'analytical'],
            '03' => ['اختيار عينة من الفواتير وتتبعها إلى العقود وأوامر البيع وسندات التسليم والتحصيل (ورقة العينات)', ['occurrence', 'accuracy'], 'sample'],
            '04' => ['اختبار الاكتمال بتتبع عينة من سندات التسليم إلى الفواتير والقيود المحاسبية', ['completeness'], 'sample'],
            '05' => ['فحص قطع المبيعات بفحص الفواتير وسندات التسليم قبل وبعد تاريخ القوائم المالية', ['cutoff'], 'detail'],
            '06' => ['فحص مردودات المبيعات والخصومات بعد نهاية الفترة', ['occurrence', 'valuation'], 'detail'],
            '07' => ['التحقق من سياسة الاعتراف بالإيراد ومدى ملاءمتها للمعيار وللعقود (الإيراد عند نقطة زمنية أو على مدى زمني)', ['occurrence', 'presentation'], 'detail'],
            '08' => ['التحقق من الإيرادات الأخرى ومستنداتها وتبويبها', ['occurrence', 'classification'], 'detail'],
        ]],
        'cost_of_revenue' => ['code' => '7100', 'title' => 'تكلفة الإيرادات والمشتريات', 'lines' => ['is.cost_of_revenue'], 'requirements' => ['تكلفة الإيرادات'], 'papers' => [],
            'standards' => ['ISA 520', 'ISA 530'], 'framework' => ['القسم 13'],
            'procedures' => [
            '01' => ['الحصول على تحليل لتكلفة الإيرادات ومطابقته مع ميزان المراجعة وحركة المخزون (أول المدة + المشتريات − آخر المدة)', ['completeness', 'accuracy'], 'detail'],
            '02' => ['تنفيذ إجراءات تحليلية على هامش الربح ونسبة التكلفة إلى الإيراد شهريًا وسنويًا', ['occurrence', 'completeness'], 'analytical'],
            '03' => ['اختيار عينة من المشتريات وتتبعها إلى أوامر الشراء والفواتير وسندات الاستلام والسداد', ['occurrence', 'accuracy'], 'sample'],
            '04' => ['فحص قطع المشتريات قبل وبعد تاريخ القوائم المالية', ['cutoff', 'completeness'], 'detail'],
            '05' => ['التحقق من تحميل التكاليف المباشرة (أجور، شحن، رسوم جمركية) على التكلفة بشكل صحيح', ['classification', 'accuracy'], 'detail'],
        ]],
        'expenses' => ['code' => '7200', 'title' => 'المصروفات العمومية والإدارية والبيعية والتمويلية', 'lines' => ['is.selling_marketing', 'is.general_admin', 'is.depreciation', 'is.amortisation', 'is.finance_cost', 'is.other_expenses', 'is.impairment_losses'], 'requirements' => ['المصاريف العمومية والإدارية والبيعية والتسويقية'], 'papers' => [],
            'standards' => ['ISA 520', 'ISA 530'], 'framework' => ['القسم 5'],
            'procedures' => [
            '01' => ['الحصول على تحليل للمصروفات حسب البند ومطابقته مع ميزان المراجعة ومقارنته بالسنة السابقة وتفسير التغيرات الجوهرية', ['completeness', 'accuracy'], 'analytical'],
            '02' => ['اختيار عينة من المصروفات وفحص مستنداتها المؤيدة واعتمادها وصحة تحميلها على الفترة', ['occurrence', 'accuracy', 'cutoff'], 'sample'],
            '03' => ['فحص المصروفات الكبيرة أو غير المعتادة أو المتكررة القيمة', ['occurrence', 'classification'], 'detail'],
            '04' => ['التحقق من عدم وجود مصروفات شخصية للملاك أو مصروفات رأسمالية ضمن المصروفات', ['occurrence', 'classification'], 'detail'],
            '05' => ['إعادة احتساب الاستهلاك وتكاليف التمويل ومطابقتها مع جداول الأصول والقروض', ['accuracy'], 'detail'],
            '06' => ['التحقق من تبويب المصروفات بين التكلفة والمصروفات البيعية والإدارية', ['classification', 'presentation'], 'detail'],
        ]],
        'completion' => ['code' => '8000', 'title' => 'الإنهاء والتقرير', 'lines' => [], 'requirements' => ['الالتزامات العرضية'], 'papers' => [],
            'standards' => ['ISA 450', 'ISA 560', 'ISA 570', 'ISA 580', 'ISA 700', 'ISA 705', 'ISA 706'], 'framework' => ['القسم 21', 'القسم 32'],
            'procedures' => [
            '01' => ['فحص الأحداث اللاحقة لتاريخ القوائم المالية حتى تاريخ التقرير (القيود والمحاضر والمراسلات اللاحقة)', ['completeness', 'presentation'], 'general'],
            '02' => ['تقييم مدى ملاءمة استخدام الإدارة لأساس الاستمرارية', ['presentation'], 'general'],
            '03' => ['الاستفسار عن القضايا والالتزامات المحتملة والارتباطات الرأسمالية والحصول على مصادقة المحامي إن وجدت', ['completeness', 'presentation'], 'general'],
            '04' => ['تنفيذ الإجراءات التحليلية النهائية على القوائم المالية', [], 'analytical'],
            '05' => ['تجميع التحريفات المكتشفة غير المصححة وتقييم أثرها مقارنة بالأهمية النسبية', [], 'general'],
            '06' => ['الحصول على خطاب إقرارات الإدارة موقعًا ومؤرخًا بتاريخ التقرير', [], 'general'],
            '07' => ['مراجعة القوائم المالية والإيضاحات للتأكد من اكتمال الإفصاحات وفق المعيار (قائمة الإفصاح)', ['presentation'], 'general'],
            '08' => ['التحقق من مطابقة القوائم المالية مع ميزان المراجعة بعد التسويات ومن أرقام المقارنة', ['accuracy'], 'general'],
            '09' => ['إبلاغ الإدارة والمكلفين بالحوكمة بأوجه القصور في الرقابة الداخلية (خطاب الإدارة)', [], 'general'],
            '10' => ['إعداد مسودة تقرير المراجع وتحديد نوع الرأي ومراجعة الشريك ورقابة الجودة على الملف قبل الإصدار', ['presentation'], 'general'],
        ]],
    ],
];
