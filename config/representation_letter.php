<?php

/*
 * Management's representation letter (خطاب إفادة الإدارة، ISA 580 as endorsed in the Kingdom), 2026-12-27, in Arabic and
 * English. The entity signs it on its own letterhead, dated the date of the auditor's report, addressed to the office.
 * App\Services\Documents\RepresentationLetter fills it for the client and year: the framework, the period, the uncorrected
 * misstatements (ISA 450, listed in an appendix), going concern (the completion memo), the Companies Law for a company, and
 * the representations the auditor adds.
 *
 * Each item: [arabic, english], with `when`: always (default), llc, misstatements, no_misstatements, gc_uncertainty, gc_ok.
 * Placeholders: :company, :office, :period_end, :framework, :entity (الشركة / المؤسسة | the Company / the Establishment).
 */
return [
    'letterhead' => ['[على الورق الرسمي للمنشأة]', '[On the entity\'s letterhead]'],
    'to' => ['السادة/ :office', 'To: :office'],
    'to_tail' => ['المحترمين', ''],
    'subject' => ['الموضوع: خطاب إفادة الإدارة بشأن مراجعة القوائم المالية لـ:company عن السنة المنتهية في :period_end', 'Subject: Management representation letter for the audit of the financial statements of :company for the year ended :period_end'],
    'greeting' => ['تحية طيبة وبعد،', 'Dear Sirs,'],
    'intro' => [
        'يُقدَّم هذا الخطاب فيما يتعلق بمراجعتكم للقوائم المالية لـ:company للسنة المنتهية في :period_end، لغرض إبداء رأي عما إذا كانت القوائم المالية تعرض بشكل عادل، من جميع الجوانب الجوهرية، وفقاً :framework.',
        'This representation letter is provided in connection with your audit of the financial statements of :company for the year ended :period_end for the purpose of expressing an opinion as to whether the financial statements are presented fairly, in all material respects, in accordance with :framework.',
    ],
    'confirm' => [
        'ونؤكد، حسب أفضل ما لدينا من معرفة واعتقاد، وبعد إجراء الاستفسارات التي رأيناها ضرورية لغرض إعلام أنفسنا بشكل مناسب، ما يلي:',
        'We confirm that, to the best of our knowledge and belief, having made such inquiries as we considered necessary for the purpose of appropriately informing ourselves:',
    ],
    'frameworks' => [
        'smes' => ['للمعيار الدولي للتقرير المالي للمنشآت الصغيرة والمتوسطة المعتمد في المملكة العربية السعودية والمعايير والإصدارات الأخرى المعتمدة من الهيئة السعودية للمراجعين والمحاسبين', 'the IFRS for SMEs that is endorsed in the Kingdom of Saudi Arabia and other standards and pronouncements that are endorsed by SOCPA'],
        'full' => ['للمعايير الدولية للتقرير المالي المعتمدة في المملكة العربية السعودية والمعايير والإصدارات الأخرى المعتمدة من الهيئة السعودية للمراجعين والمحاسبين', 'IFRS that are endorsed in the Kingdom of Saudi Arabia and other standards and pronouncements that are endorsed by SOCPA'],
    ],
    'entity' => ['llc' => ['الشركة', 'the Company'], 'sole_proprietorship' => ['المؤسسة', 'the Establishment']],

    'sections' => [
        [
            'title' => ['أولاً: القوائم المالية', 'Financial statements'],
            'items' => [
                ['ar' => 'لقد وفينا بمسؤولياتنا، المنصوص عليها في شروط ارتباط المراجعة، عن إعداد القوائم المالية وعرضها بشكل عادل وفقاً :framework.', 'en' => 'We have fulfilled our responsibilities, as set out in the terms of the audit engagement, for the preparation and fair presentation of the financial statements in accordance with :framework.'],
                ['ar' => 'إن الطرق والبيانات والافتراضات المهمة التي استخدمناها في إعداد التقديرات المحاسبية والإفصاحات المتعلقة بها مناسبة لتحقيق الإثبات أو القياس أو الإفصاح بما يتفق مع الإطار المنطبق.', 'en' => 'The methods, data and significant assumptions used by us in making accounting estimates and their related disclosures are appropriate to achieve recognition, measurement or disclosure that is in accordance with the applicable framework.'],
                ['ar' => 'تمت المحاسبة عن العلاقات والمعاملات مع الأطراف ذات العلاقة والإفصاح عنها بشكل مناسب وفقاً لمتطلبات الإطار المنطبق.', 'en' => 'Related party relationships and transactions have been appropriately accounted for and disclosed in accordance with the requirements of the applicable framework.'],
                ['ar' => 'تم تعديل القوائم المالية أو الإفصاح فيها عن جميع الأحداث اللاحقة لتاريخ القوائم المالية التي يتطلب الإطار المنطبق تعديلها أو الإفصاح عنها.', 'en' => 'All events subsequent to the date of the financial statements and for which the applicable framework requires adjustment or disclosure have been adjusted or disclosed.'],
                ['ar' => 'إن آثار التحريفات غير المصححة غير جوهرية، منفردة ومجتمعة، على القوائم المالية ككل. وقائمة هذه التحريفات مرفقة بهذا الخطاب.', 'en' => 'The effects of uncorrected misstatements are immaterial, both individually and in the aggregate, to the financial statements as a whole. A list of the uncorrected misstatements is attached to this letter.', 'when' => 'misstatements'],
                ['ar' => 'لم تُبلغونا بأي تحريفات غير مصححة في القوائم المالية.', 'en' => 'You have not informed us of any uncorrected misstatements in the financial statements.', 'when' => 'no_misstatements'],
                ['ar' => 'تمت المحاسبة عن جميع الدعاوى القضائية والمطالبات الفعلية أو المحتملة، التي ينبغي أخذ آثارها في الحسبان عند إعداد القوائم المالية، والإفصاح عنها وفقاً للإطار المنطبق.', 'en' => 'All known actual or possible litigation and claims whose effects should be considered when preparing the financial statements have been accounted for and disclosed in accordance with the applicable framework.'],
                ['ar' => 'تم احتساب مخصص الزكاة (وضريبة الدخل إن وجدت) وفقاً للأنظمة واللوائح الصادرة عن هيئة الزكاة والضريبة والجمارك، وتم تقديم جميع الإقرارات المستحقة، ولا توجد ربوط أو التزامات أخرى غير مسجلة.', 'en' => 'The provision for zakat (and income tax, where applicable) has been computed in accordance with the regulations issued by the Zakat, Tax and Customs Authority, all returns due have been filed, and there are no unrecorded assessments or other obligations.'],
                ['ar' => 'لا توجد لدى :entity خطط أو نوايا يمكن أن تغير بشكل جوهري القيم الدفترية للأصول والالتزامات أو تصنيفها كما تظهر في القوائم المالية، ولدى :entity سند ملكية واضح لجميع أصولها، ولا توجد أي رهون أو أعباء على أصولها غير مفصح عنها.', 'en' => ':Entity has no plans or intentions that may materially affect the carrying value or classification of assets and liabilities reflected in the financial statements; :entity has satisfactory title to all its assets, and there are no liens or encumbrances on them that have not been disclosed.'],
                ['ar' => 'لا نعتزم تصفية :entity أو إيقاف عملياتها، وأساس الاستمرارية في المحاسبة مناسب.', 'en' => 'We do not intend to liquidate :entity or to cease its operations, and the going concern basis of accounting is appropriate.', 'when' => 'gc_ok'],
                ['ar' => 'لقد أفصحنا لكم عن جميع المعلومات ذات الصلة بقدرة :entity على البقاء كمنشأة مستمرة، بما في ذلك الأحداث أو الظروف المهمة وخطط الإدارة لمعالجتها، وتم الإفصاح عنها في القوائم المالية، ونرى أن هذه الخطط قابلة للتنفيذ.', 'en' => 'We have disclosed to you all information relevant to the ability of :entity to continue as a going concern, including significant events or conditions and management\'s plans to address them, which are disclosed in the financial statements, and we believe these plans are feasible.', 'when' => 'gc_uncertainty'],
            ],
        ],
        [
            'title' => ['ثانياً: المعلومات المقدمة', 'Information provided'],
            'items' => [
                ['ar' => 'لقد زودناكم بإمكانية الوصول إلى جميع المعلومات التي نعلم أنها ذات صلة بإعداد القوائم المالية، مثل السجلات والمستندات والأمور الأخرى.', 'en' => 'We have provided you with access to all information of which we are aware that is relevant to the preparation of the financial statements, such as records, documentation and other matters.'],
                ['ar' => 'لقد زودناكم بالمعلومات الإضافية التي طلبتموها منا لغرض المراجعة، وبإمكانية الوصول غير المقيد إلى الأشخاص داخل :entity الذين رأيتم ضرورة الحصول منهم على أدلة المراجعة.', 'en' => 'We have provided you with additional information that you have requested from us for the purpose of the audit, and unrestricted access to persons within :entity from whom you determined it necessary to obtain audit evidence.'],
                ['ar' => 'تم تسجيل جميع المعاملات في السجلات المحاسبية وهي معروضة في القوائم المالية.', 'en' => 'All transactions have been recorded in the accounting records and are reflected in the financial statements.'],
                ['ar' => 'لقد أفصحنا لكم عن نتائج تقييمنا لخطر أن تكون القوائم المالية محرفة بشكل جوهري نتيجة لغش.', 'en' => 'We have disclosed to you the results of our assessment of the risk that the financial statements may be materially misstated as a result of fraud.'],
                ['ar' => 'لقد أفصحنا لكم عن جميع المعلومات المتعلقة بأي غش أو اشتباه في غش نعلم به ويمس :entity، ويشمل الإدارة أو الموظفين الذين لهم أدوار مهمة في الرقابة الداخلية أو آخرين يمكن أن يكون للغش من جانبهم أثر جوهري على القوائم المالية.', 'en' => 'We have disclosed to you all information in relation to fraud or suspected fraud that we are aware of and that affects :entity and involves management, employees who have significant roles in internal control, or others where the fraud could have a material effect on the financial statements.'],
                ['ar' => 'لقد أفصحنا لكم عن جميع المعلومات المتعلقة بأي ادعاءات بحدوث غش أو اشتباه في غش، تؤثر على القوائم المالية :of_entity، أبلغها موظفون أو موظفون سابقون أو محللون أو جهات تنظيمية أو غيرهم.', 'en' => 'We have disclosed to you all information in relation to allegations of fraud, or suspected fraud, affecting the financial statements of :entity communicated by employees, former employees, analysts, regulators or others.'],
                ['ar' => 'لقد أفصحنا لكم عن جميع حالات عدم الالتزام أو الاشتباه في عدم الالتزام بالأنظمة واللوائح المعروفة التي ينبغي أخذ آثارها في الحسبان عند إعداد القوائم المالية.', 'en' => 'We have disclosed to you all known instances of non-compliance or suspected non-compliance with laws and regulations whose effects should be considered when preparing the financial statements.'],
                ['ar' => 'لقد أفصحنا لكم عن هوية الأطراف ذات العلاقة بـ:entity وجميع العلاقات والمعاملات مع الأطراف ذات العلاقة التي نعلم بها.', 'en' => 'We have disclosed to you the identity of :entity\'s related parties and all the related party relationships and transactions of which we are aware.'],
                ['ar' => 'التزمت :entity بأحكام نظام الشركات وعقد التأسيس، وأفصحنا لكم عن أي مخالفة لها نعلم بها.', 'en' => ':Entity has complied with the provisions of the Regulations for Companies and its Articles of Association, and we have disclosed to you any violation of them of which we are aware.', 'when' => 'llc'],
            ],
        ],
    ],
    'extra_title' => ['ثالثاً: إفادات أخرى', 'Other representations'],
    'closing' => ['وتفضلوا بقبول فائق الاحترام والتقدير،', 'Yours faithfully,'],
    'for' => ['عن :company', 'For and on behalf of :company'],
    'signature' => ['الاسم', 'Name', 'الصفة', 'Title', 'التوقيع', 'Signature', 'التاريخ', 'Date'],
    'stamp' => ['الختم', 'Stamp'],
    'signatories' => [
        'llc' => [['المدير العام', 'General Manager'], ['المدير المالي', 'Finance Manager']],
        'sole_proprietorship' => [['المالك', 'Owner']],
    ],
    'appendix' => [
        'title' => ['مرفق: ملخص التحريفات غير المصححة', 'Attachment: Summary of uncorrected misstatements'],
        'columns' => [['البيان', 'Description'], ['المبلغ (ريال سعودي)', 'Amount (SAR)'], ['الأثر على الربح أو الخسارة', 'Effect on profit or loss']],
        'total' => ['الإجمالي', 'Total'],
    ],
];
