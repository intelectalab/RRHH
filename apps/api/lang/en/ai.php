<?php

return [
    'help' => [
        'explanation' => 'Answer built only from :count help center article(s) you can open; check the cited sources. The assistant does not see your data or take actions.',
        'no_sources' => 'I could not find an article in the help you can see that answers your question. You can forward it to HR.',
        'limit_reached' => 'You reached the help assistant question limit for this period.',
    ],
    'settings' => [
        'unknown_role' => 'One of the roles does not exist in your organization.',
    ],
    'purged' => 'Expired content cleared in :count AI uses.',
    'drafts' => [
        'explanation' => 'AI draft built from your instructions and :count context item(s) you can see. Review and edit it: nothing is published or applied until a person accepts and uses it.',
        'fake' => [
            'variant' => 'Version :n',
            'job_description' => "Job description (draft)\n\nPurpose of the role: :instructions\n\nMain responsibilities, requirements and competencies to be completed by the owner.\n\nContext used: :context",
            'announcement' => "Announcement (draft)\n\nHello team,\n\n:instructions\n\nThank you.\n\nContext used: :context",
            'interview_questions' => "Interview questions (draft)\n\n1. Tell us about an experience related to: :instructions\n2. What result did you achieve and how did you measure it?\n3. What would you do differently today?\n\nContext used: :context",
            'feedback' => "Feedback (draft)\n\nWhat we value: :instructions\n\nImprovement opportunities and next steps to agree in the conversation.\n\nContext used: :context",
        ],
    ],
    'tools' => [
        'headcount' => ['name' => 'Headcount', 'definition' => 'People with an active employment at the date (active, suspended or leaving), within your scope.', 'unit' => 'people'],
        'joiners' => ['name' => 'Hires', 'definition' => 'Employments with a hire date within the period, within your scope.', 'unit' => 'people'],
        'leavers' => ['name' => 'Exits', 'definition' => 'Employments with a termination date within the period, within your scope.', 'unit' => 'people'],
        'turnover_rate' => ['name' => 'Turnover rate', 'definition' => 'Exits in the period over average headcount (start and end of the period), as a percentage.', 'unit' => '%'],
        'average_salary' => ['name' => 'Average base salary', 'definition' => 'Average current base salary per currency of active people in your scope. Sensitive data: requires a field permission.', 'unit' => ''],
        'my_vacation_balance' => ['name' => 'My vacation balance', 'definition' => 'Vacation days available on your employment today, as in My space.', 'unit' => 'days'],
        'my_last_payslip' => ['name' => 'My last payslip', 'definition' => 'Net pay of your last published payslip, as in My space.', 'unit' => ''],
    ],
    'query' => [
        'no_tool' => 'I could not find an indicator for that question. I can answer about: :indicators.',
        'denied' => 'The question about ":indicator" exceeds your permissions, so I cannot show the figure.',
        'fact' => 'Value: :value :unit. Definition: :definition Filters: :filters.',
        'explanation' => 'Answer with the indicator ":indicator" computed with your permissions and scope. Filters: :filters. The AI chose the indicator; it did not generate database queries.',
        'unknown_metric' => 'That indicator cannot be explained.',
        'current_period' => 'Current period',
        'previous_period' => 'Previous period',
        'explain_question' => 'Explain the change in :indicator between the previous and the current period.',
        'variation' => ':indicator went from :previous to :current (change: :variation %). Figures computed with your permissions and scope.',
    ],
    'personal' => [
        'no_tool' => 'I can answer about your vacation balance or your last payslip. For other data, check My space.',
        'fact' => 'Value: :value. Definition: :definition',
        'explanation' => 'Answer with your ":indicator" data, as you see it in My space. The assistant does not look up other people\'s data.',
    ],
    'summaries' => [
        'no_cv_text' => 'The candidate has no CV text to summarize.',
        'paragraph' => 'CV paragraph :n',
        'cv_question' => 'Summarize the experience, education and skills in the CV without evaluating or comparing the candidate.',
        'cv_explanation' => 'AI summary based on :count cited CV paragraph(s). It does not score, discard or rank candidates: a person evaluates.',
        'below_threshold' => 'There are not enough responses with comments to summarize without risking anonymity (minimum :min).',
        'comment' => 'Comment :n',
        'survey_question' => 'Summarize the recurring themes of the comments without identifying anyone.',
        'survey_explanation' => 'AI summary of :count comment(s); generated because the anonymity threshold (:min) was met. Comments are not linked to responses or people.',
    ],
];
