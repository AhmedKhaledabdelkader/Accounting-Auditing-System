<?php

/* The planning papers (2026-12-07): understanding the entity, the internal control evaluation, the planning memo, and the manager's and partner's home. */
return [
    'dates' => [
        'planning_meeting' => 'Planning meeting with management', 'interim_visit' => 'Interim visit', 'fieldwork_start' => 'Fieldwork start',
        'fieldwork_end' => 'Fieldwork end', 'manager_review' => 'Manager review', 'partner_review' => 'Partner review',
        'report_deadline' => 'Report deadline', 'filing_deadline' => 'Filing deadline (Qawaem)',
    ],
    'missing' => [
        'answers' => 'Answer every control question.', 'approach' => 'Choose the audit approach (substantive or combined).', 'reliance' => 'Name the controls relied upon in the combined approach.',
        'policies_assessment' => 'Assess whether the accounting policies are appropriate.', 'policies_comment' => 'Say what should change in the policies.',
        'explanations' => 'Explain every significant change in the analytics.', 'analytics_conclusion' => 'Write the analytics conclusion.',
        'strategy' => 'Save the overall strategy.', 'materiality' => 'Approve the materiality first.', 'dates_order' => 'The dates are out of order: fieldwork start, then end, then the report deadline.',
    ],
    'saved' => 'Saved.',
    'letter_name' => 'Management letter',
    'memo_name' => 'Planning memo',
    'acceptance' => [
        'risks' => ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'],
        'missing' => [
            'questions' => 'Answer every acceptance question.', 'decision' => 'Record the acceptance or continuance decision.', 'safeguards' => 'State the safeguards (high risk, or accepted with safeguards).',
            'predecessor' => 'Record the communication with the predecessor auditor (name and date) on a first engagement.', 'eqr' => 'Decide whether the file needs an engagement quality review.',
            'eqr_user' => 'Assign the engagement quality reviewer.', 'declarations' => 'One or more team members have not declared independence.', 'team' => 'Assign the file team first.',
        ],
        'eqr_not_staff' => 'The engagement quality reviewer must be active office staff with partner sign-off level.',
        'eqr_on_team' => 'The engagement quality reviewer cannot be on the file team.',
        'not_member' => 'Only the file team and the quality reviewer declare, each for themselves.',
        'declared' => 'Independence declaration recorded.',
    ],
    'journals' => [
        'errors' => [
            'no_header' => 'No header row found: debit and credit columns and a third (date, entry number or account) are needed.',
            'empty' => 'No entries with amounts in the file.', 'unreadable' => 'The file could not be read.', 'no_statements' => 'No uploaded account statements can serve as the journal.',
            'no_journal' => 'Upload the journal first.', 'has_results' => 'An entry with a recorded result cannot be removed: clear the result first.',
        ],
    ],
    'partner' => [
        'not_partner' => 'Only the file partner performs the final review.',
        'not_eqr' => 'Only the assigned quality reviewer clears the quality review.',
        'question_unknown' => 'Question not found.',
        'question_answered_only' => 'A question is closed after it is answered.',
        'not_ready' => 'The review is concluded only after every matter is seen, the questions closed and the quality review cleared.',
    ],
    'closure' => [
        'already_closed' => 'The file is already closed.', 'not_ready' => 'The file is closed only when every closing requirement is met.', 'not_closed' => 'The file is not closed: edit it directly.',
        'not_partner' => 'Only the file partner closes the file.',
        'locked' => 'The file was closed and archived on :date: no changes. Any addition is recorded as an amendment after closure.',
    ],
    'dashboard' => [
        'view_unknown' => 'Unknown view.',
    ],
];
