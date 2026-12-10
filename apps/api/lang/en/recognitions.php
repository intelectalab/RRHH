<?php

return [
    'catalog' => [
        'name_required' => 'Enter the name.',
        'sort_order_invalid' => 'The order must be a whole number.',
        'value_required' => 'Choose an active company value.',
    ],
    'wall' => [
        'recipients_required' => 'Choose at least one person to recognize.',
        'recipient_invalid' => 'One of the chosen people does not have an active employment.',
        'self_recognition' => 'You cannot recognize yourself.',
        'value_required' => 'Choose an active company value.',
        'badge_invalid' => 'The badge is not active or does not belong to the chosen value.',
        'message_required' => 'Write the recognition message.',
        'visibility_invalid' => 'Choose whether the recognition is public, for the team or private.',
        'reaction_invalid' => 'Choose a reaction from the list.',
        'comment_required' => 'Write the comment.',
        'reason_required' => 'Enter the reason for hiding the post.',
        'hidden' => 'The post is hidden by moderation.',
    ],
    'report' => [
        'date_invalid' => 'Enter a valid date (YYYY-MM-DD).',
        'filter_invalid' => 'The filter is not valid.',
        'range_invalid' => 'The end date cannot be before the start date.',
        'sections' => [
            'value' => 'By value',
            'unit' => 'By unit',
            'receiver' => 'Recognized',
            'giver' => 'Who recognizes',
        ],
    ],
];
