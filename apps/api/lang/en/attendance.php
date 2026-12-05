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
    'app' => [
        'outside_geofence' => 'You are outside the allowed area to clock in. Move closer to your site or work point.',
        'selfie_consent_required' => 'To send a photo you must first accept the use of the clock-in selfie.',
        'selfie_required' => 'Your company requires a selfie to clock in. Take the photo and try again.',
        'selfie_invalid' => 'The photo is not valid. Use a JPG, PNG or WebP image.',
        'no_location' => 'no location',
        'distance' => ':m m from the allowed area',
        'no_consent' => 'You do not have a current consent for the selfie.',
    ],
    'selfie' => [
        'consent_text' => 'I authorize that, when I clock in from the app, a photo of me is taken as evidence of the punch. The photo is stored with restricted access and deleted when the company retention period ends. If the company turns on liveness detection, the photo is only analyzed to check that I am a person present; no facial recognition is performed. I can revoke this authorization at any time and keep clocking in without a photo.',
        'purpose_name' => 'Clock-in selfie',
        'purpose_description' => 'Photo taken when clocking in from the app as evidence of the punch and, if the company turns it on, liveness detection (ADR 0036).',
    ],
    'geofences' => [
        'invalid_point' => 'The latitude or longitude is not valid.',
        'site_unknown' => 'The selected site does not exist.',
    ],
    'crews' => [
        'supervisor_unknown' => 'The selected supervisor has no active employment.',
        'employment_unknown' => 'The selected person has no active employment.',
        'geofence_unknown' => 'The selected work point does not exist or is archived.',
        'not_crew_member' => 'You can only clock in current members of your crew.',
        'member_overlap' => 'The person already has a crew assignment starting after that date.',
        'member_ended' => 'The assignment was already ended.',
        'end_before_start' => 'The end date cannot be before the assignment start.',
        'archived' => 'The crew is archived.',
        'photo_invalid' => 'The group photo is not valid. Use a JPG, PNG or WebP image.',
    ],
    'purge' => [
        'done' => 'Clock-in selfies deleted by retention: :count.',
    ],
];
