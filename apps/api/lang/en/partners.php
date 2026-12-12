<?php

return [
    'access_revoked' => 'The company revoked the firm\'s access.',
    'client_limit' => 'The firm reached the number of clients in its plan and cannot link another one.',
    'client_setup_failed' => 'The client could not be set up: the administrator or the payroll role is missing.',
    'delegate_name' => ':name (:firm)',
    'unknown_role' => 'The role does not exist in the organization.',
    'unknown_entity' => 'The company does not exist in the organization.',
    'unknown_firm' => 'There is no active accounting firm with that tax ID.',
    'already_granted' => 'That firm already has active access. Revoke it before granting another one.',
    'already_revoked' => 'Access was already revoked.',
    'client_role' => [
        'name' => 'Firm client',
        'description' => 'Client company of an accounting firm: sends period updates, approves payroll and downloads payslips.',
    ],
    'batch' => [
        'unknown_clients' => 'Some organizations are not active clients of the firm.',
        'step_failed' => 'This step could not be completed.',
    ],
    'portal' => [
        'not_ready' => 'This period\'s payroll is not calculated yet or is already closed.',
        'segregation' => 'Approval must come from someone at the company other than whoever calculated the payroll, and not from a firm account.',
        'comment_required' => 'State the reason for sending it back.',
    ],
];
