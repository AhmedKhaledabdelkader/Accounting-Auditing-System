<?php

// B3 (2026-12-04): users, roles, file teams and the permission-change log (the API's words).
return [
    'levels' => ['prepared' => 'Auditor (prepares)', 'reviewed' => 'Audit manager (reviews)', 'approved' => 'Partner (approves)'],
    'team_roles' => ['preparer' => 'Auditor', 'reviewer' => 'Audit manager', 'partner' => 'Partner'],
    'statuses' => ['pending' => 'Awaiting approval', 'active' => 'Active', 'disabled' => 'Disabled'],
    'actions' => [
        'user_changed' => 'User role or status changed',
        'role_changed' => 'Role permissions changed',
        'team_changed' => 'File team changed',
    ],
    'saved' => 'Saved.',
    'team_saved' => 'The file team was saved.',
    'role_saved' => 'The role permissions were saved.',
    'not_found' => 'No such user in your office.',
    'role_not_found' => 'No such role.',
    'role_required' => 'Choose a role before activating the user.',
    'self' => "You can't disable your own account or remove your own admin rights.",
    'last_admin' => 'The office must keep at least one active administrator.',
    'member_not_staff' => 'A team member must be an active member of your office staff.',
    'team_needs_preparer' => 'The team needs at least one auditor (preparer).',
    'member_level' => 'The role of ":name" does not allow the ":team_role" place on the team.',
    'invite' => 'Join ":office" on Smart Auditor: create your account at :url and enter the office code :code. The office administrator activates it once approved.',
    'forbidden' => "You don't have permission for this. Ask your office administrator for the right permission.",
];
