<?php

return [
    'projects' => [
        'invalid_filter' => 'Invalid status filter.',
        'code_taken' => 'A project with that code already exists.',
        'task_code_taken' => 'A task with that code already exists in the project.',
        'member_exists' => 'The person is already a project member.',
        'employment_unknown' => 'The selected person has no active employment.',
        'legal_entity_unknown' => 'The selected company does not exist.',
        'cost_center_unknown' => 'The selected cost center does not exist.',
        'invalid_dates' => 'The end date cannot be before the start date.',
        'closed' => 'The project is closed: it does not accept changes or new time entries.',
        'project_unknown' => 'The project does not exist.',
        'project_not_chargeable' => 'The project is not active on that date: it does not accept time entries.',
        'not_project_member' => 'Only project members can charge time to it.',
        'task_not_chargeable' => 'The task is not active or does not belong to this project.',
    ],
    'sheets' => [
        'exists' => 'The timesheet for the week of :date already exists.',
        'not_editable' => 'The timesheet was already submitted or approved: the approver must return it before it can change.',
        'outside_period' => 'The date is outside the timesheet week.',
        'hours_invalid' => 'Hours must be greater than zero and no more than 24.',
        'day_over_24' => ':date adds up to more than 24 hours.',
        'empty' => 'The timesheet has no hours.',
        'difference_unjustified' => 'The charged hours differ from the hours worked according to attendance beyond the tolerance: add a justification to submit the timesheet.',
        'reason_required' => 'Enter the reason for returning it.',
        'managed_by_flow' => 'The timesheet is decided in the approval center.',
        'not_own' => 'You cannot approve or return your own timesheet.',
        'not_approver' => 'Only the manager, HR or the lead of a project in the timesheet can approve it.',
        'invalid_filter' => 'Invalid timesheet status.',
        'returned_by_flow' => 'Returned in the approval center.',
    ],
    'costs' => [
        'group_by_invalid' => 'Group by project, client, cost center or person.',
        'range_too_long' => 'Costing is queried in ranges of up to :days days.',
    ],
];
