<?php

return [
    'requisitions' => [
        'position_not_found' => 'The position does not exist.',
        'position_has_requisition' => 'The position already has an open requisition.',
        'position_required' => 'Your company requires opening the requisition on an approved, free position.',
        'not_editable' => 'Only a draft requisition can be edited. If it was returned, fix it and submit it again.',
        'reason_required' => 'Provide the reason.',
        'managed_by_flow' => 'This requisition is decided by your organization\'s approval flow.',
        'description_required' => 'Complete the description and requirements before submitting the requisition.',
        'invalid_amount' => 'Enter a valid amount, zero or greater, with up to two decimals.',
        'invalid_team' => 'The selection team must be a list of users of the organization.',
        'invalid_range' => 'The maximum of the salary range cannot be lower than the minimum.',
        'flow_rejected' => 'The approval flow rejected the requisition.',
        'flow_cancelled' => 'The requisition approval was cancelled.',
    ],
    'postings' => [
        'closes_in_past' => 'The closing date has already passed.',
        'closes_before_opens' => 'The closing date cannot be earlier than the opening date.',
        'boards_required' => 'Choose at least one job board to publish on external boards.',
    ],
    'career_site' => [
        'invalid_branding' => 'Branding accepts a primary color (#RRGGBB), logo and cover.',
        'invalid_seo' => 'Metadata accepts a title and a description.',
    ],
];
