<?php

// The messages of the engagement file's API (app/Http/Controllers/Api): what was not found, and the refusals the pages show otherwise.
return [
    'not_found' => [
        'company' => 'No such company.',
        'code_group' => 'No such code-group mark.',
        'risk' => 'No such risk for this client.',
        'sample' => 'No such sample for this year.',
        'area' => 'Unknown area of the audit program.',
        'procedure' => 'No such procedure, or it is one of the program\'s own, which can\'t be deleted.',
        'entry' => 'No such entry for this client.',
        'misstatement' => 'No such misstatement, or it was not typed by hand.',
        'step' => 'Unknown step of the engagement file.',
        'note' => 'No such review note for this client.',
        'letter' => 'Unknown letter.',
        'request_letter' => 'No such request for this client, or it carries no letter.',
        'request' => 'This client has no such request.',
        'trial_request' => 'No such trial request.',
        'file' => 'This client has no such file.',
        'office' => 'No such office.',
    ],
    'misstatement_not_manual' => 'Only a misstatement typed by hand can be edited; those of the entries and the samples follow them (only «corrected» can change).',
];
