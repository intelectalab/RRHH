<?php

// ANA-1 a ANA-6 · Analítica.
return [
    'errors' => [
        'future_period' => 'The period cannot end in a future month.',
        'range' => 'The start month cannot be after the end month.',
        'range_too_long' => 'The period cannot exceed 36 months.',
        'filter_invalid' => 'The filter is not valid.',
        'group_invalid' => 'The segmentation is not valid.',
        'month_invalid' => 'Use the YYYY-MM format.',
        'drill_down_not_available' => 'This indicator is only shown in aggregate: it has no list of people.',
        'metrics_required' => 'Choose 1 to 20 indicators.',
        'metric_unavailable' => 'The indicator :metric is not available.',
        'name_required' => 'Enter a name (up to 120 characters).',
        'template_invalid' => 'The template does not exist.',
        'role_invalid' => 'The role does not exist.',
        'layout_invalid' => 'The layout is not valid.',
        'boolean' => 'Must be true or false.',
        'too_many_widgets' => 'A dashboard allows up to 30 widgets.',
        'widget_invalid' => 'The widget is not valid.',
        'widget_not_allowed' => 'You do not have permission to add the widget :metric.',
        'widget_source_required' => 'The widget needs an indicator or a report.',
        'grid_invalid' => 'The widget position or size is not valid.',
    ],
    'segment_others' => 'Others (small groups)',
    'segment_unassigned' => 'Unassigned',
    'widget_untitled' => 'Widget',
    'refresh_done' => 'Analytics layer reloaded in :count organizations.',
    'templates' => [
        'rrhh' => 'HR dashboard',
        'admin_empresa' => 'Leadership dashboard',
        'payroll' => 'Payroll dashboard',
        'manager' => 'Manager dashboard',
        'general' => 'General dashboard',
    ],
    'metrics' => [
        'headcount' => [
            'name' => 'Headcount',
        ],
        'average_headcount' => [
            'name' => 'Average headcount',
        ],
        'hires' => [
            'name' => 'Hires',
        ],
        'terminations' => [
            'name' => 'Terminations',
        ],
        'turnover_rate' => [
            'name' => 'Turnover',
        ],
        'avg_tenure_years' => [
            'name' => 'Average tenure',
        ],
        'trainees_headcount' => [
            'name' => 'Trainees',
        ],
        'promotions' => [
            'name' => 'Promotions',
        ],
        'transfers' => [
            'name' => 'Transfers',
        ],
        'internal_mobility_rate' => [
            'name' => 'Internal mobility',
        ],
        'absence_days' => [
            'name' => 'Absence days',
        ],
        'absence_days_per_employee' => [
            'name' => 'Absenteeism per person',
        ],
        'late_days' => [
            'name' => 'Late arrivals',
        ],
        'overtime_hours' => [
            'name' => 'Overtime hours',
        ],
        'labor_cost' => [
            'name' => 'Labor cost',
        ],
        'salary_distribution' => [
            'name' => 'Salary distribution',
        ],
        'training_completions' => [
            'name' => 'Completed trainings',
        ],
        'sst_accidents' => [
            'name' => 'Work accidents',
        ],
        'open_requisitions' => [
            'name' => 'Open requisitions',
        ],
        'requisitions_filled' => [
            'name' => 'Filled requisitions',
        ],
        'time_to_fill_days' => [
            'name' => 'Time to fill',
        ],
        'diversity_sex' => [
            'name' => 'Diversity by sex',
        ],
        'diversity_age' => [
            'name' => 'Diversity by age',
        ],
    ],
];
