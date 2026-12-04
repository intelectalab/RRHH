<?php

return [
    'punches' => [
        'no_employment' => 'You have no active employment to clock in with.',
        'employment_unknown' => 'The employment does not exist or is outside your scope.',
        'client_id_conflict' => 'That punch identifier was already used for another worker.',
        'invalid_kind' => 'The punch type or method is not valid.',
        'invalid_filter' => 'The filter is not valid.',
        'not_correctable' => 'This punch was already replaced, is an annulment or is a duplicate: correct its latest version.',
        'correction_no_change' => 'The correction changes neither the time nor the type.',
        'future' => 'The corrected time cannot be in the future.',
    ],
    'devices' => [
        'code_exists' => 'A device with that code already exists.',
        'invalid_transition' => 'The device does not allow that action in its current status.',
        'bad_token' => 'The device credential is not valid.',
        'disabled' => 'The device is disabled.',
        'site_unknown' => 'The site does not exist.',
    ],
    'networks' => [
        'invalid_cidr' => 'The network is not valid: use an IP address or CIDR notation (for example 190.12.0.0/16).',
        'scope_unknown' => 'The company or site does not exist.',
    ],
    'kiosk' => [
        'qr_invalid' => 'The QR code is not valid.',
        'qr_expired' => 'The QR code expired: generate a new one.',
        'qr_used' => 'This QR code was already used: generate a new one.',
        'pin_invalid' => 'Wrong document or PIN.',
        'pin_locked' => 'The PIN is locked after failed attempts. Try later or use your QR.',
        'not_allowed' => 'This worker cannot clock in.',
    ],
    'unmatched' => [
        'not_pending' => 'This punch was already resolved or discarded.',
    ],
    'import' => [
        'invalid_time' => 'The time is not valid (use HH:MM or HH:MM:SS).',
        'invalid_kind' => 'The punch type is not valid (in, out, break start or break end).',
        'future' => 'The punch cannot be in the future.',
        'outside_employment' => 'The date is outside the employment (before hire or after termination).',
        'already_imported' => 'This punch was already imported.',
        'overlap' => 'There is already a punch of the same type at that time (overlap).',
        'already_corrected' => 'The imported punch already has a correction: it cannot be undone.',
        'reverted' => 'Import undone.',
    ],
];
