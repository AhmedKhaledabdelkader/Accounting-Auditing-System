<?php

/*
 * The acceptance or continuance of a client's year (ISA 210 / ISA 220 / ISQM 1, 2026-12-08): the questions the partner
 * answers before the work, each with the answer that raises the engagement's risk (`risk_if`). Where the client's file
 * already says the answer (the registration, the articles, the trial balance, the team) it is suggested with its source
 * (App\Services\Engagement\AcceptanceReview), the accountant confirms it. Codes are kept once used (the answers are saved by them).
 *
 * The risk: an integrity doubt is high at once; otherwise high from three answers that raise it, medium from one.
 */
return [
    'questions' => [
        // The client: integrity, legality, the business.
        'Q1' => ['group' => 'client', 'risk_if' => 'yes', 'text' => 'هل توجد معلومات تثير الشك في نزاهة الملاك أو الإدارة أو سمعتهم؟', 'integrity' => true],
        'Q2' => ['group' => 'client', 'risk_if' => 'no',  'text' => 'هل السجل التجاري ساري ونشاط المنشأة مشروع ومعروف؟'],
        'Q3' => ['group' => 'client', 'risk_if' => 'yes', 'text' => 'هل توجد مؤشرات على شك في قدرة المنشأة على الاستمرار (خسائر متراكمة، عجز رأس المال العامل)؟'],
        'Q4' => ['group' => 'client', 'risk_if' => 'yes', 'text' => 'هل كان رأي المراجع على قوائم السنة السابقة معدلًا (متحفظًا أو معاكسًا أو امتناعًا)؟'],
        'Q5' => ['group' => 'client', 'risk_if' => 'yes', 'text' => 'هل توجد قيود على نطاق المراجعة تفرضها الإدارة أو صعوبة متوقعة في الحصول على الأدلة؟'],
        // The office: competence, time, ethics.
        'Q6' => ['group' => 'office', 'risk_if' => 'no',  'text' => 'هل يتوفر لدى المكتب فريق بالكفاءة والوقت اللازمين (معد ومدير مراجعة وشريك)؟'],
        'Q7' => ['group' => 'office', 'risk_if' => 'yes', 'text' => 'هل يقدم المكتب للعميل خدمات أخرى غير المراجعة (مسك دفاتر، إعداد قوائم، استشارات) قد تسبب تهديد المراجعة الذاتية؟'],
        'Q8' => ['group' => 'office', 'risk_if' => 'yes', 'text' => 'هل تتجاوز أتعاب هذا العميل 15% من إجمالي أتعاب المكتب، أو توجد أتعاب متأخرة أو مشروطة بالنتيجة؟'],
        'Q9' => ['group' => 'office', 'risk_if' => 'yes', 'text' => 'هل يوجد تعارض مصالح أو نزاع قضائي بين المكتب أو أحد أعضاء الفريق والعميل؟'],
        'Q10' => ['group' => 'office', 'risk_if' => 'yes', 'text' => 'هل تجاوزت مدة ارتباط الشريك بهذا العميل المدة النظامية للتناوب؟'],
        // The terms: the engagement letter (ISA 210).
        'Q11' => ['group' => 'terms', 'risk_if' => 'no', 'text' => 'هل اتُّفق مع الإدارة على شروط الارتباط وإطار التقرير المالي المقبول وأقرّت بمسؤولياتها في خطاب الارتباط؟'],
    ],

    'groups' => ['client', 'office', 'terms'],
    'answers' => ['yes', 'no', 'na'],
    'decisions' => ['accept', 'accept_with_safeguards', 'decline'],
    'risks' => ['low', 'medium', 'high'],

    // The engagement quality review (ISQM 2): suggested when any of these holds.
    'eqr_reasons' => ['high_risk', 'going_concern', 'prior_modified', 'public_interest'],
];
