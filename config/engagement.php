<?php

/*
 * The engagement file (ملف الارتباط): a client's year as six phases, each of steps in the office's order (2026-11-23):
 *  1 acceptance, the client's details and permanent file; 2 the trial balances, this year and last; 3 the opening balances and
 *  last year's statements; 4 the classification; 5 understanding the entity and the risks; 6 the materiality; 7 the audit plan
 *  (each area with its risks, assertions, procedures and the client's requests); 8 the evidence (the requirements, the working
 *  papers, the recalculations); 9 the samples and tests; 10 the findings, the adjusting entries and the misstatements (ISA 450);
 *  11 zakat and tax (after the entries: they change them); 12 the final statements and notes; 13 the completion memo
 *  (subsequent events, going concern, representations); 14 the partner's review and the release.
 *
 * Each step: its number (several pages may share one), its phase, the client's page, the work page of the side menu, the
 * steps it `requires` (the page is locked until they are done; `materiality` must be approved) and the ones it comes `after`
 * (said as a blocker, the page stays open). Read by App\Services\Engagement\Engagement; the pages only show what it says.
 */
return [
    'phases' => ['acceptance', 'data_intake', 'planning', 'fieldwork', 'completion', 'reporting'],

    // Whether a step whose requirements aren't done refuses its page (the brief's rule). Off only in the older tests.
    'enforce_locks' => env('ENGAGEMENT_LOCKS', true),

    // خطة 9/10 (البند 6): the methodology a file is worked under. A file keeps the version it started with (stamped on its
    // plan's first save); a new version (new rules, new checks) is raised here with its effective date.
    'methodology' => [
        'version' => '2026.12',
        'effective' => '2026-12-13',
        'name_ar' => 'منهجية المراجع الذكي: القفل المتدرج وسجل الاستثناءات والتتبع',
    ],

    'steps' => [
        'acceptance'     => ['n' => 1,  'phase' => 'acceptance',  'route' => 'clients.edit',                  'work' => null,                 'requires' => [],                               'after' => []],
        // 2026-12-08: the acceptance checklist, the team's independence and the quality reviewer (ISA 210/220, ISQM 1/2).
        'independence'   => ['n' => 1,  'phase' => 'acceptance',  'route' => 'clients.show',                  'work' => null,                 'requires' => [],                               'after' => ['acceptance']],
        'trial_balance'  => ['n' => 2,  'phase' => 'data_intake', 'route' => 'clients.file.trial-balance',    'work' => 'work.trial-balance', 'requires' => [],                               'after' => ['acceptance']],
        'prior'          => ['n' => 3,  'phase' => 'data_intake', 'route' => 'clients.file.prior',            'work' => 'work.prior',         'requires' => [],                               'after' => ['trial_balance']],
        'classification' => ['n' => 4,  'phase' => 'data_intake', 'route' => 'clients.file.classification',   'work' => 'work.classification', 'requires' => [],                              'after' => ['trial_balance']],
        // 2026-12-07: understanding the entity and the internal control (ISA 315) come before the risks (said, not enforced).
        'understanding'  => ['n' => 5,  'phase' => 'planning',    'route' => 'clients.show',                  'work' => null,                 'requires' => [],                               'after' => ['classification']],
        'controls'       => ['n' => 5,  'phase' => 'planning',    'route' => 'clients.show',                  'work' => null,                 'requires' => [],                               'after' => ['understanding']],
        'risks'          => ['n' => 5,  'phase' => 'planning',    'route' => 'clients.file.risks',            'work' => 'work.risks',         'requires' => ['classification'],               'after' => ['prior', 'understanding', 'controls']],
        'materiality'    => ['n' => 6,  'phase' => 'planning',    'route' => 'clients.file.materiality',      'work' => 'work.materiality',   'requires' => ['classification'],               'after' => ['risks']],
        'procedures'     => ['n' => 7,  'phase' => 'planning',    'route' => 'clients.file.procedures',       'work' => 'work.procedures',    'requires' => ['risks', 'materiality'],         'after' => []],
        // The planning memo (ISA 300): the strategy over the materiality approved; signed by the preparer, approved by the reviewer.
        'planning_memo'  => ['n' => 7,  'phase' => 'planning',    'route' => 'clients.show',                  'work' => null,                 'requires' => ['materiality'],                  'after' => ['understanding', 'controls', 'risks', 'procedures']],
        'requirements'   => ['n' => 8,  'phase' => 'fieldwork',   'route' => 'clients.show',                  'work' => 'work.requirements',  'requires' => [],                               'after' => []],
        'papers'         => ['n' => 8,  'phase' => 'fieldwork',   'route' => 'clients.file.papers',           'work' => 'work.papers',        'requires' => [],                               'after' => ['trial_balance']],
        'recalc'         => ['n' => 8,  'phase' => 'fieldwork',   'route' => 'clients.file.recalculation',    'work' => 'work.recalc',        'requires' => [],                               'after' => ['trial_balance']],
        'sampling'       => ['n' => 9,  'phase' => 'fieldwork',   'route' => 'clients.file.sampling',         'work' => 'work.sampling',      'requires' => ['materiality'],                  'after' => ['risks']],
        'findings'       => ['n' => 10, 'phase' => 'fieldwork',   'route' => 'clients.file.findings',         'work' => 'work.findings',      'requires' => [],                               'after' => ['papers', 'recalc']],
        // The journal entries tested (ISA 240.32): on the materiality approved (the large entries are the performance's).
        'journals'       => ['n' => 10, 'phase' => 'fieldwork',   'route' => 'clients.show',                  'work' => null,                 'requires' => [],                               'after' => ['trial_balance', 'materiality']],
        'adjustments'    => ['n' => 10, 'phase' => 'fieldwork',   'route' => 'clients.file.adjustments',      'work' => 'work.adjustments',   'requires' => ['classification'],               'after' => ['findings', 'sampling']],
        'zakat'          => ['n' => 11, 'phase' => 'completion',  'route' => 'clients.file.zakat',            'work' => 'work.zakat',         'requires' => [],                               'after' => ['papers', 'recalc', 'adjustments']],
        'statements'     => ['n' => 12, 'phase' => 'completion',  'route' => 'clients.file.statements',       'work' => 'work.statements',    'requires' => [],                               'after' => ['zakat']],
        'completion'     => ['n' => 13, 'phase' => 'completion',  'route' => 'clients.file.completion',       'work' => 'work.completion',    'requires' => ['procedures', 'adjustments'],    'after' => ['papers', 'recalc', 'statements']],
        // The partner's final review (ISA 220.32): the matters of the file seen, the questions closed, the quality review cleared.
        'partner_review' => ['n' => 14, 'phase' => 'reporting',   'route' => 'clients.show',                  'work' => null,                 'requires' => ['completion'],                   'after' => ['statements']],
        'release'        => ['n' => 14, 'phase' => 'reporting',   'route' => 'clients.file.release',          'work' => 'work.release',       'requires' => ['completion'],                   'after' => []],
        // 2026-12-29: the Qawaem (Ministry of Commerce) filing: started when the file is downloaded, done when the filing is recorded.
        'qawaem'         => ['n' => 15, 'phase' => 'reporting',   'route' => 'clients.show',                  'work' => null,                 'requires' => [],                               'after' => ['release']],
        // The file assembled and closed (ISA 230.14): read only from then on.
        'archive'        => ['n' => 15, 'phase' => 'reporting',   'route' => 'clients.show',                  'work' => null,                 'requires' => [],                               'after' => ['release']],
    ],

    // The steps the preparer signs to call them done (the others are done by their work), and the reviewer after.
    'signed' => ['risks', 'adjustments', 'completion', 'planning_memo', 'independence', 'journals'],

    // The release's own gates (2026-12-08): the report isn't approved nor issued before the team's independence is confirmed,
    // the journal entries tested and the partner's final review concluded. Off only in the older tests (phpunit.xml).
    'release_gates' => env('ENGAGEMENT_RELEASE_GATES', true),
    'gate_steps' => ['independence', 'journals', 'partner_review'],

    // The opinions (ISA 700/705/706) and what each allows.
    'opinions' => ['unmodified', 'qualified', 'adverse', 'disclaimer'],
];
