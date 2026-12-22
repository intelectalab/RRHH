<?php

/**
 * Textos por defecto de los avisos (NOT-1). Cada organización puede reemplazarlos en
 * Configuración → Mensajes. Las variables van entre llaves: {name}.
 */
return [
    'email' => [
        'open' => 'Open',
        'footer' => 'This is an automated message from your HR platform. We will never ask for your password by email.',
    ],
    'templates' => [
        'compliance.notice_assigned' => [
            'in_app' => ['subject' => 'Authority request assigned', 'body' => 'You were assigned notice {reference} for {company}; due {due_on}.'],
            'email' => ['subject' => 'You have an authority request', 'body' => "Hi {name}:\n\nYou were assigned notice {reference} for {company} at {organization}. It is due on {due_on}.\n\nReview it here: {link}"],
        ],
        'compliance.notice_due' => [
            'in_app' => ['subject' => 'Request due soon', 'body' => 'Notice {reference} for {company} is due on {due_on}.'],
            'email' => ['subject' => 'An authority request is due soon', 'body' => "Hi {name}:\n\nNotice {reference} for {company} is due on {due_on}.\n\nReview it here: {link}"],
        ],
        'compliance.notice_overdue' => [
            'in_app' => ['subject' => 'Request overdue', 'body' => 'Notice {reference} for {company} was due on {due_on} with no recorded answer.'],
            'email' => ['subject' => 'An authority request is overdue', 'body' => "Hi {name}:\n\nNotice {reference} for {company} was due on {due_on} with no recorded answer.\n\nReview it here: {link}"],
        ],
        'compliance.mailbox_unchecked' => [
            'in_app' => ['subject' => 'Electronic mailbox not checked', 'body' => 'No mailbox check was recorded for {company} in the last {days} business days.'],
            'email' => ['subject' => 'The electronic mailbox check is missing', 'body' => "Hi {name}:\n\nNo daily electronic mailbox check was recorded for {company} in the last {days} business days.\n\nRecord it here: {link}"],
        ],
        'unions.leave_exceeded' => [
            'in_app' => ['subject' => 'Union leave over the allowance', 'body' => '{employee} used {used} days of union leave in {year}; the allowance is {granted}. Authorization required.'],
            'email' => ['subject' => 'Union leave over the allowance', 'body' => "Hi {name}:\n\nA union representative exceeded the {year} union leave allowance. Review and authorize the excess.\n\nSee it here: {link}"],
        ],
        'unions.agreement_expiring' => [
            'in_app' => ['subject' => 'Collective agreement expiring', 'body' => 'The agreement “{agreement}” with {union} expires on {valid_to}. Record the continuity decision.'],
            'email' => ['subject' => 'A collective agreement is expiring', 'body' => "Hi {name}:\n\nThe agreement “{agreement}” with {union} expires on {valid_to}. Record the continuity decision.\n\nSee it here: {link}"],
        ],
        'privacy.request_due' => [
            'in_app' => ['subject' => 'Personal data request due soon', 'body' => 'A {kind} request is due on {due_on} ({days} business days).'],
            'email' => ['subject' => 'A personal data request is due soon', 'body' => "Hi {name}:\n\nA {kind} request is due on {due_on}. Handle it before the deadline.\n\nSee it here: {link}"],
        ],
        'privacy.incident_due' => [
            'in_app' => ['subject' => 'Data incident to notify', 'body' => 'Incident «{incident}» must be notified to the authority before {due_at}.'],
            'email' => ['subject' => 'A data incident must be notified', 'body' => "Hi {name}:\n\nIncident «{incident}» must be notified to the authority before {due_at}.\n\nSee it here: {link}"],
        ],
        'approval.pending' => [
            'in_app' => ['subject' => 'Request to approve', 'body' => '{requester} sent a {type} request (level {level}).'],
            'email' => ['subject' => 'You have a request to approve', 'body' => "Hi {name},\n\nYou have a {type} request waiting for your decision at {organization}.\n\nReview it here: {link}\n\nFor security, details are only shown after signing in."],
        ],
        'approval.reminder' => [
            'in_app' => ['subject' => 'Reminder: request to approve', 'body' => '{requester}\'s {type} request is still waiting for your decision.'],
            'email' => ['subject' => 'Reminder: you have a request to approve', 'body' => "Hi {name},\n\nA {type} request is still waiting for your decision at {organization}.\n\nReview it here: {link}"],
        ],
        'approval.escalated' => [
            'in_app' => ['subject' => 'Request escalated to you', 'body' => '{requester}\'s {type} request is overdue and now needs your decision.'],
            'email' => ['subject' => 'An overdue request was assigned to you', 'body' => "Hi {name},\n\nA {type} request is overdue and now needs your decision at {organization}.\n\nReview it here: {link}"],
        ],
        'approval.approved' => [
            'in_app' => ['subject' => 'Your request was approved', 'body' => 'Your {type} request was approved.'],
            'email' => ['subject' => 'Your request was approved', 'body' => "Hi {name},\n\nYour {type} request was approved.\n\nSee the details here: {link}"],
        ],
        'approval.rejected' => [
            'in_app' => ['subject' => 'Your request was rejected', 'body' => 'Your {type} request was rejected: “{reason}”.'],
            'email' => ['subject' => 'Your request was rejected', 'body' => "Hi {name},\n\nYour {type} request was rejected. The reason is in the app.\n\nSee it here: {link}"],
        ],
        'task.assigned' => [
            'in_app' => ['subject' => 'New task assigned', 'body' => '{title} · due {due_on}'],
            'email' => ['subject' => 'You have a new task', 'body' => "Hi {name},\n\nYou were assigned a task at {organization}: {title}.\n\nOpen it here: {link}"],
        ],
        'task.overdue' => [
            'in_app' => ['subject' => 'Overdue task', 'body' => '{title} was due on {due_on}.'],
            'email' => ['subject' => 'You have an overdue task', 'body' => "Hi {name},\n\nThe task “{title}” was due on {due_on}.\n\nOpen it here: {link}"],
        ],
        'automation.notice' => [
            'in_app' => ['subject' => '{title}', 'body' => '{message}'],
            'email' => ['subject' => '{title}', 'body' => "Hi {name},\n\n{message}\n\nMore details here: {link}"],
        ],
        'automation.failing' => [
            'in_app' => ['subject' => 'An automation is failing', 'body' => 'The rule “{rule}” failed {count} times in a row. Last error: {error}'],
            'email' => ['subject' => 'An automation is failing', 'body' => "Hi {name},\n\nThe automation rule “{rule}”, which you own, failed {count} times in a row.\n\nLast error: {error}\n\nReview it here: {link}"],
        ],
        'webhook.failing' => [
            'in_app' => ['subject' => 'A webhook stopped delivering', 'body' => 'The subscription “{endpoint}” used up {count} attempts and is now failing. Check the receiver and resume it.'],
            'email' => ['subject' => 'A webhook stopped delivering', 'body' => "Hi {name},\n\nThe webhook subscription “{endpoint}” ({url}) used up {count} delivery attempts and is now failing. It receives no new events until you resume it.\n\nReview it here: {link}"],
        ],
        'automation.paused' => [
            'in_app' => ['subject' => 'An automation paused itself', 'body' => 'The rule “{rule}” was paused because it ran too many times in a row. Review it before turning it back on.'],
            'email' => ['subject' => 'An automation paused itself', 'body' => "Hi {name},\n\nThe automation rule “{rule}” paused itself because it ran too many times in one hour (possible loop). Review it before turning it back on.\n\nOpen it here: {link}"],
        ],
        'account.security' => [
            'in_app' => ['subject' => 'Account security notice', 'body' => '{event}'],
            'email' => ['subject' => 'Account security notice', 'body' => "Hi {name},\n\n{event}\n\nIf this was not you, contact HR right away."],
        ],
        'organization.suspended' => [
            'in_app' => ['subject' => 'Your organization was suspended', 'body' => 'Your organization was suspended: {reason}. Data is kept; contact support to resolve it.'],
            'email' => ['subject' => 'Your organization was suspended', 'body' => "Hi {name},\n\nThe organization {organization} was suspended. Reason: {reason}.\n\nWhile it is suspended, its users cannot sign in. Data is kept. Contact GestiaHR support to resolve it."],
        ],
        'organization.reactivated' => [
            'in_app' => ['subject' => 'Your organization is active again', 'body' => 'The organization is active again. All its data is still available.'],
            'email' => ['subject' => 'Your organization is active again', 'body' => "Hi {name},\n\nThe organization {organization} is active again and its users can sign in. All data is still available.\n\n{link}"],
        ],
        'organization.activated' => [
            'in_app' => ['subject' => 'Your organization is now active', 'body' => 'The trial ended and the organization is now active.'],
            'email' => ['subject' => 'Your organization is now active', 'body' => "Hi {name},\n\nThe organization {organization} moved from trial to active. Everything recorded during the trial is kept.\n\n{link}"],
        ],
        'organization.cancelled' => [
            'in_app' => ['subject' => 'Your organization was cancelled', 'body' => 'The organization was cancelled: {reason}. Data is kept until {retention_until}.'],
            'email' => ['subject' => 'Your organization was cancelled', 'body' => "Hi {name},\n\nThe organization {organization} was cancelled. Reason: {reason}.\n\nIts data is kept until {retention_until}. Until then you can ask support for a full export or for reactivation."],
        ],
        'notifications.email_bounced' => [
            'in_app' => ['subject' => 'An email bounced', 'body' => '{user}\'s email bounced and is no longer used. Fix it in their account or reactivate it from the delivery log.'],
            'email' => ['subject' => 'An email in your organization bounced', 'body' => "Hi {name},\n\n{user}'s email bounced at {organization} and is no longer used; their notices arrive in the app or by text message.\n\nFix it here: {link}"],
        ],
        'people.dependent_majority' => [
            'in_app' => ['subject' => 'A dependent child reached legal age', 'body' => 'Check whether the child of {employee} remains a dependent (studies, disability) or deregister them.'],
            'email' => ['subject' => 'Review a dependent', 'body' => "Hello {name}:\n\nA dependent child of {employee} reached legal age at {organization}. Check whether they remain a dependent or deregister them.\n\nReview it here: {link}"],
        ],
        'people.bank_account_requested' => [
            'in_app' => ['subject' => 'A payment account was registered in your name', 'body' => 'The account ending in {last4} was registered for your payments. If you did not request it, tell HR right away.'],
            'email' => ['subject' => 'A payment account was registered in your name', 'body' => "Hello {name}:\n\nAt {organization}, the account ending in {last4} was registered for your payments and awaits approval.\n\nIf you did not request it, tell HR right away."],
        ],
        'people.bank_account_changed' => [
            'in_app' => ['subject' => 'Your payment account changed', 'body' => 'Your payments will go to the account ending in {last4}. If you did not request it, tell HR right away.'],
            'email' => ['subject' => 'Your payment account changed', 'body' => "Hello {name}:\n\nAt {organization}, your payments will now go to the account ending in {last4}.\n\nIf you did not request it, tell HR right away."],
        ],
        'absences.subsidy_started' => [
            'in_app' => ['subject' => '{employee} has {days} subsidy days to file', 'body' => "{employee}'s leave becomes subsidized from {starts_on} ({days} days). File the reimbursement claim and track it."],
            'email' => ['subject' => '{employee} has {days} subsidy days to file', 'body' => "Hi {name}:\n\nAt {organization}, {employee}'s leave becomes subsidized from {starts_on} ({days} days). File the reimbursement claim and track it here: {link}"],
        ],
        'exports.ready' => [
            'in_app' => ['subject' => 'Your {resource} export is ready', 'body' => 'The {resource} file ({rows} rows) is ready to download.'],
            'email' => ['subject' => 'Your {resource} export is ready', 'body' => "Hi {name},\n\nIn {organization}, the {resource} file ({rows} rows) is ready to download here: {link}"],
        ],
        'exports.failed' => [
            'in_app' => ['subject' => 'The {resource} export could not be generated', 'body' => 'The {resource} export did not finish. Request it again; if it keeps failing, contact support.'],
            'email' => ['subject' => 'The {resource} export could not be generated', 'body' => "Hi {name},\n\nIn {organization}, the {resource} export did not finish. Request it again here: {link}"],
        ],
        'reports.run_ready' => [
            'in_app' => ['subject' => 'The report {report} is ready', 'body' => 'The report {report} ({rows} rows) has finished running.'],
            'email' => ['subject' => 'The report {report} is ready', 'body' => "Hi {name},\n\nIn {organization}, the report {report} ({rows} rows) has finished running. See it here: {link}"],
        ],
        'reports.run_failed' => [
            'in_app' => ['subject' => 'The report {report} could not be run', 'body' => 'The report {report} did not complete. Run it again; if it happens again, contact support.'],
            'email' => ['subject' => 'The report {report} could not be run', 'body' => "Hi {name},\n\nIn {organization}, the report {report} did not complete. Run it again here: {link}"],
        ],
        'reports.scheduled_ready' => [
            'in_app' => ['subject' => 'New delivery of the report {report}', 'body' => '{owner} scheduled the report {report} ({rows} rows), run with their permissions. When you open it you will only see what your permissions allow.'],
            'email' => ['subject' => 'New delivery of the report {report}', 'body' => "Hi {name},\n\nIn {organization}, {owner} scheduled the report {report}, run with their permissions. For security we do not attach data: open it here and you will only see what your permissions allow: {link}"],
        ],
        'reports.scheduled_ready_in_app' => [
            'in_app' => ['subject' => 'New delivery of the report {report}', 'body' => '{owner} scheduled the report {report} ({rows} rows), run with their permissions. When you open it you will only see what your permissions allow.'],
            'email' => ['subject' => 'New delivery of the report {report}', 'body' => "Hi {name},\n\nIn {organization}, {owner} scheduled the report {report}. Open it here: {link}"],
        ],
        'reports.scheduled_no_access' => [
            'in_app' => ['subject' => 'There is a delivery of the report {report}', 'body' => '{owner} included you in the delivery of the report {report}, but you do not have access to its data. Ask {owner} or HR for access.'],
            'email' => ['subject' => 'There is a delivery of the report {report}', 'body' => "Hi {name},\n\nIn {organization}, {owner} included you in the delivery of the report {report}, but you do not have access to its data. Ask {owner} or HR for access."],
        ],
        'reports.delivery_cancelled' => [
            'in_app' => ['subject' => 'A delivery of the report {report} was cancelled', 'body' => 'The report {report} was not sent to {recipient} because they no longer have access (terminated or inactive user). Review the recipients.'],
            'email' => ['subject' => 'A delivery of the report {report} was cancelled', 'body' => "Hi {name},\n\nIn {organization}, the report {report} was not sent to {recipient} because they no longer have access. Review the recipients here: {link}"],
        ],
        'team.birthday' => [
            'in_app' => ['subject' => '{employee}\'s birthday', 'body' => '{date} is the birthday of {employee}, from your team.'],
            'email' => ['subject' => '{employee}\'s birthday', 'body' => "Hello {name}:\n\nIn {organization}, {date} is the birthday of {employee}, from your team.\n\nSee your team's dates here: {link}"],
        ],
        'team.anniversary' => [
            'in_app' => ['subject' => '{employee} completes {years} years at the company', 'body' => 'On {date}, {employee}, from your team, completes {years} years since joining.'],
            'email' => ['subject' => '{employee} completes {years} years at the company', 'body' => "Hello {name}:\n\nIn {organization}, on {date}, {employee}, from your team, completes {years} years since joining.\n\nSee your team's dates here: {link}"],
        ],
        'contracts.probation_ending' => [
            'in_app' => ['subject' => '{employee}\'s probation ends soon', 'body' => '{employee}\'s probation period ends on {ends_on}. Review their performance before that date.'],
            'email' => ['subject' => '{employee}\'s probation ends soon', 'body' => "Hello {name}:\n\nIn {organization}, {employee}'s probation period ends on {ends_on}. Review their performance and decide before that date.\n\nReview it here: {link}"],
        ],
        'contracts.expiring' => [
            'in_app' => ['subject' => '{employee}\'s contract ends in {days_left} days', 'body' => '{employee}\'s contract ends on {ends_on}. {explanation} Decide whether to renew it, convert it to an indefinite contract or let it end.'],
            'email' => ['subject' => '{employee}\'s contract ends in {days_left} days', 'body' => "Hello {name}:\n\nIn {organization}, {employee}'s contract ends on {ends_on} ({days_left} days left). {explanation}\n\nDecide whether to renew it, convert it to an indefinite contract or let it end: {link}"],
        ],
        'recruiting.stage_task' => [
            'in_app' => ['subject' => 'Recruiting task: {candidate}', 'body' => '{candidate} moved to {stage}. {task}'],
            'email' => ['subject' => 'Recruiting task: {candidate}', 'body' => "Hello {name}:\n\nIn {organization}, {candidate} moved to {stage}. {task}\n\nReview it here: {link}"],
        ],
        'recruiting.internal_application' => [
            'in_app' => ['subject' => '{employee} applied to an internal opening', 'body' => '{employee} is moving forward in the process for “{title}”.'],
            'email' => ['subject' => '{employee} applied to an internal opening', 'body' => "Hello {name}:\n\nIn {organization}, {employee}, from your team, is moving forward in the process for the internal opening “{title}”.\n\nMore details: {link}"],
        ],
        'contracts.cap_approaching' => [
            'in_app' => ['subject' => '{employee} is close to the fixed-term contract cap', 'body' => 'When the contract ending on {ends_on} is over, {employee} will be close to the allowed cap. {explanation} Renewing could turn the contract into an indefinite one by law.'],
            'email' => ['subject' => '{employee} is close to the fixed-term contract cap', 'body' => "Hello {name}:\n\nIn {organization}, when the contract ending on {ends_on} is over, {employee} will be close to the fixed-term contract cap. {explanation}\n\nRenewing could turn the contract into an indefinite one by law. Review it here: {link}"],
        ],
        'documents.expiring' => [
            'in_app' => ['subject' => '{document} expires in {days_left} days', 'body' => '{document} ({type}) of {employee} expires on {expires_on}. Request or upload the renewed version before then.'],
            'email' => ['subject' => '{document} expires in {days_left} days', 'body' => "Hello {name}:\n\nIn {organization}, {document} ({type}) of {employee} expires on {expires_on} ({days_left} days left).\n\nRequest or upload the renewed version before then: {link}"],
        ],
        'documents.expired' => [
            'in_app' => ['subject' => '{document} has expired', 'body' => '{document} ({type}) of {employee} expired on {expires_on}. Upload the current version to bring the file up to date.'],
            'email' => ['subject' => '{document} has expired', 'body' => "Hello {name}:\n\nIn {organization}, {document} ({type}) of {employee} expired on {expires_on}.\n\nUpload the current version to bring the file up to date: {link}"],
        ],
        'documents.requested' => [
            'in_app' => ['subject' => 'A document is requested from you: {document}', 'body' => 'Human Resources asks you for {document} by {due_on}. {instructions} Submit it from your portal, under My documents.'],
            'email' => ['subject' => 'A document is requested from you: {document}', 'body' => "Hi {name}:\n\nAt {organization}, Human Resources asks you for {document} by {due_on}.\n\n{instructions}\n\nSubmit it from your portal: {link}"],
        ],
        'documents.rejected' => [
            'in_app' => ['subject' => 'Your document {document} needs changes', 'body' => 'Human Resources returned {document} ({type}): {reason} Upload a corrected version.'],
            'email' => ['subject' => 'Your document {document} needs changes', 'body' => "Hello {name}:\n\nIn {organization}, Human Resources returned {document} ({type}): {reason}\n\nUpload a corrected version: {link}"],
        ],
        'signatures.requested' => [
            'in_app' => ['subject' => 'Document to sign: {document}', 'body' => 'You have a document to sign: {document}.'],
            'email' => ['subject' => 'Document to sign: {document}', 'body' => "Hello {name}:\n\nAt {organization} you have a document to sign: {document}.\n\nReview and sign it here: {link}"],
        ],
        'signatures.completed' => [
            'in_app' => ['subject' => 'Signing completed: {document}', 'body' => 'Everyone signed {document}. The signature certificate is in the file.'],
            'email' => ['subject' => 'Signing completed: {document}', 'body' => "Hello {name}:\n\nAt {organization}, everyone signed {document}. The signature certificate is in the file.\n\nView: {link}"],
        ],
        'signatures.declined' => [
            'in_app' => ['subject' => 'Signature declined: {document}', 'body' => '{signer} declined to sign {document}: {reason}'],
            'email' => ['subject' => 'Signature declined: {document}', 'body' => "Hello {name}:\n\nAt {organization}, {signer} declined to sign {document}.\nReason: {reason}\n\nView: {link}"],
        ],
        'certificates.requested' => [
            'in_app' => ['subject' => 'Certificate to issue: {certificate}', 'body' => '{employee} requested a {certificate}. Review it and issue or reject it.'],
            'email' => ['subject' => 'Certificate to issue: {certificate}', 'body' => "Hi {name}:\n\nAt {organization}, {employee} requested a {certificate} from their portal.\n\nIssue or reject it here: {link}"],
        ],
        'certificates.issued' => [
            'in_app' => ['subject' => 'Your {certificate} is ready', 'body' => 'Your {certificate} is now in your documents. Download it whenever you need it.'],
            'email' => ['subject' => 'Your {certificate} is ready', 'body' => "Hi {name}:\n\nAt {organization}, your {certificate} was issued and saved in your documents.\n\nDownload it here: {link}"],
        ],
        'certificates.rejected' => [
            'in_app' => ['subject' => 'Your {certificate} was not issued', 'body' => 'Human Resources did not issue your {certificate}: {reason}'],
            'email' => ['subject' => 'Your {certificate} was not issued', 'body' => "Hi {name}:\n\nAt {organization}, Human Resources did not issue your {certificate}: {reason}\n\nCheck your requests here: {link}"],
        ],
        'objectives.approval_requested' => [
            'in_app' => ['subject' => 'Objective to approve: {employee}', 'body' => '{employee} submitted the objective “{objective}” for your approval.'],
            'email' => ['subject' => 'Objective to approve: {employee}', 'body' => "Hi {name},\n\nAt {organization}, {employee} submitted the objective “{objective}” for your approval.\n\nReview it here: {link}"],
        ],
        'objectives.at_risk' => [
            'in_app' => ['subject' => 'Objective at risk: {objective}', 'body' => '{employee}’s objective “{objective}” is at risk: {reason}'],
            'email' => ['subject' => 'Objective at risk: {objective}', 'body' => "Hi {name},\n\nAt {organization}, {employee}’s objective “{objective}” is at risk: {reason}\n\nReview it here: {link}"],
        ],
        'objectives.stale' => [
            'in_app' => ['subject' => 'Update your objective: {objective}', 'body' => 'Your objective “{objective}” has had no progress update for {days} days.'],
            'email' => ['subject' => 'Update your objective: {objective}', 'body' => "Hi {name},\n\nAt {organization}, your objective “{objective}” has had no progress update for {days} days. Record your progress here: {link}"],
        ],
        'skills.validation_requested' => [
            'in_app' => ['subject' => 'Skill to validate: {employee}', 'body' => '{employee} declared the skill “{skill}” and is waiting for your validation.'],
            'email' => ['subject' => 'Skill to validate: {employee}', 'body' => "Hi {name},\n\nAt {organization}, {employee} declared the skill “{skill}” and is waiting for your validation.\n\nReview it here: {link}"],
        ],
        'skills.expiring' => [
            'in_app' => ['subject' => 'Expiring: {skill}', 'body' => '{employee}’s skill or certification “{skill}” expires or must be revalidated on {date}.'],
            'email' => ['subject' => 'Expiring: {skill}', 'body' => "Hi {name},\n\nAt {organization}, {employee}’s skill or certification “{skill}” expires or must be revalidated on {date}.\n\nReview it here: {link}"],
        ],
        'learning.course_assigned' => [
            'in_app' => ['subject' => 'New course: {course}', 'body' => 'You were assigned the course "{course}". Due date: {due_on}.'],
            'email' => ['subject' => 'New course: {course}', 'body' => "Hello {name}:\n\nAt {organization} you were assigned the course \"{course}\". Due date: {due_on}.\n\nStart it here: {link}"],
        ],
        'learning.course_due_soon' => [
            'in_app' => ['subject' => 'Course due soon: {course}', 'body' => 'The course "{course}" is due on {due_on}.'],
            'email' => ['subject' => 'Course due soon: {course}', 'body' => "Hello {name}:\n\nAt {organization}, the course \"{course}\" is due on {due_on}.\n\nContinue it here: {link}"],
        ],
        'learning.course_overdue' => [
            'in_app' => ['subject' => 'Overdue course: {course}', 'body' => 'The course "{course}" for {employee} passed its due date ({due_on}) without being completed.'],
            'email' => ['subject' => 'Overdue course: {course}', 'body' => "Hello {name}:\n\nAt {organization}, the course \"{course}\" for {employee} passed its due date ({due_on}) without being completed.\n\nReview it here: {link}"],
        ],
        'learning.certificate_expiring' => [
            'in_app' => ['subject' => 'Certificate expiring: {certificate}', 'body' => 'The certificate "{certificate}" for {employee} expires on {date}.'],
            'email' => ['subject' => 'Certificate expiring: {certificate}', 'body' => "Hello {name}:\n\nAt {organization}, the certificate \"{certificate}\" for {employee} expires on {date}. A recertification enrollment was created.\n\nReview it here: {link}"],
        ],
        'grievances.assigned' => [
            'in_app' => ['subject' => 'Case assigned: {case}', 'body' => 'You were assigned case {case}. Review it in the complaints channel.'],
            'email' => ['subject' => 'Case assigned: {case}', 'body' => "Hello {name}:\n\nAt {organization}: You were assigned case {case}. Review it in the complaints channel.\n\nReview it here: {link}"],
        ],
        'grievances.deadline_due' => [
            'in_app' => ['subject' => 'Deadline approaching: {case}', 'body' => 'The «{deadline}» deadline of case {case} is due on {due_on}.'],
            'email' => ['subject' => 'Deadline approaching: {case}', 'body' => "Hello {name}:\n\nAt {organization}: The «{deadline}» deadline of case {case} is due on {due_on}.\n\nReview it here: {link}"],
        ],
        'grievances.deadline_overdue' => [
            'in_app' => ['subject' => 'Deadline missed: {case}', 'body' => 'The «{deadline}» deadline of case {case} passed on {due_on} without action.'],
            'email' => ['subject' => 'Deadline missed: {case}', 'body' => "Hello {name}:\n\nAt {organization}: The «{deadline}» deadline of case {case} passed on {due_on} without action.\n\nReview it here: {link}"],
        ],
        'grievances.pending_admission' => [
            'in_app' => ['subject' => 'Complaints to admit: {count}', 'body' => 'There are {count} received complaints awaiting admission.'],
            'email' => ['subject' => 'Complaints to admit: {count}', 'body' => "Hello {name}:\n\nAt {organization}: There are {count} received complaints awaiting admission.\n\nReview it here: {link}"],
        ],
        'grievances.reporter_message' => [
            'in_app' => ['subject' => 'New message in {case}', 'body' => 'The reporter wrote in case {case}.'],
            'email' => ['subject' => 'New message in {case}', 'body' => "Hello {name}:\n\nAt {organization}: The reporter wrote in case {case}.\n\nReview it here: {link}"],
        ],
        'discipline.charge_notified' => [
            'in_app' => ['subject' => 'Charges notified {case}', 'body' => 'You were notified of charges. You can submit your defense until {due_on}.'],
            'email' => ['subject' => 'Charges notified {case}', 'body' => "Hello {name}:\n\nAt {organization}: You were notified of charges. You can submit your defense until {due_on}.\n\nReview it here: {link}"],
        ],
        'discipline.defense_reminder' => [
            'in_app' => ['subject' => 'Defense due soon: {case}', 'body' => 'The defense period of case {case} ends on {due_on}.'],
            'email' => ['subject' => 'Defense due soon: {case}', 'body' => "Hello {name}:\n\nAt {organization}: The defense period of case {case} ends on {due_on}.\n\nReview it here: {link}"],
        ],
        'discipline.defense_received' => [
            'in_app' => ['subject' => 'Defense received: {case}', 'body' => 'The defense for case {case} was received.'],
            'email' => ['subject' => 'Defense received: {case}', 'body' => "Hello {name}:\n\nAt {organization}: The defense for case {case} was received.\n\nReview it here: {link}"],
        ],
        'discipline.measure_notified' => [
            'in_app' => ['subject' => 'Measure notified: {case}', 'body' => 'The measure of case {case} was notified.'],
            'email' => ['subject' => 'Measure notified: {case}', 'body' => "Hello {name}:\n\nAt {organization}: The measure of case {case} was notified.\n\nReview it here: {link}"],
        ],
        'discipline.reported' => [
            'in_app' => ['subject' => 'Incident reported: {case}', 'body' => 'A manager reported an incident; case {case} was opened.'],
            'email' => ['subject' => 'Incident reported: {case}', 'body' => "Hello {name}:\n\nAt {organization}: A manager reported an incident; case {case} was opened.\n\nReview it here: {link}"],
        ],
        'surveys.invited' => [
            'in_app' => ['subject' => 'New survey: {survey}', 'body' => 'You are invited to answer the survey "{survey}". It closes on {closes_on}.'],
            'email' => ['subject' => 'Your opinion matters: {survey}', 'body' => "Hello {name}:\n\nAt {organization}, you are invited to answer the survey \"{survey}\". It closes on {closes_on}.\n\nAnswer it here: {link}"],
        ],
        'surveys.reminder' => [
            'in_app' => ['subject' => 'Reminder: {survey}', 'body' => 'The survey "{survey}" is still open until {closes_on}.'],
            'email' => ['subject' => 'Reminder: {survey}', 'body' => "Hello {name}:\n\nAt {organization}, the survey \"{survey}\" is still open until {closes_on}. If you already answered, ignore this message.\n\nAnswer it here: {link}"],
        ],
        'surveys.action_plan_overdue' => [
            'in_app' => ['subject' => 'Action plan overdue: {plan}', 'body' => 'The action plan "{plan}" was due on {due_on} and is not complete.'],
            'email' => ['subject' => 'Action plan overdue: {plan}', 'body' => "Hello {name}:\n\nAt {organization}, the action plan \"{plan}\" was due on {due_on} and is not complete.\n\nReview it here: {link}"],
        ],
        'attendance.outside_geofence' => [
            'in_app' => ['subject' => 'Punch outside the area: {employee}', 'body' => '{employee} clocked in at {time} outside the allowed area ({distance}).'],
            'email' => ['subject' => 'Punch outside the area: {employee}', 'body' => "Hello {name}:\n\nAt {organization}, {employee} clocked in at {time} outside the allowed area ({distance}). The punch was flagged.\n\nReview it here: {link}"],
        ],
        'shifts.published' => [
            'in_app' => ['subject' => 'Your schedule from {from} to {to} is published', 'body' => 'Your shifts from {from} to {to} ({days} days) are now available.'],
            'email' => ['subject' => 'Your schedule from {from} to {to} is published', 'body' => "Hello {name}:\n\nAt {organization}, your shifts from {from} to {to} ({days} days) were published.\n\nReview them here: {link}"],
        ],
        'shifts.changed' => [
            'in_app' => ['subject' => 'Your shift on {date} changed', 'body' => 'Your shift on {date} is now: {shift}. {reason}'],
            'email' => ['subject' => 'Your shift on {date} changed', 'body' => "Hello {name}:\n\nAt {organization}, your shift on {date} changed. It is now: {shift}. {reason}\n\nReview your schedule here: {link}"],
        ],
        'shifts.swap_requested' => [
            'in_app' => ['subject' => '{employee} proposes swapping your shift on {date}', 'body' => '{employee} wants to swap shifts with you on {date}. Accept or decline it from your schedule.'],
            'email' => ['subject' => '{employee} proposes swapping your shift on {date}', 'body' => "Hello {name}:\n\nAt {organization}, {employee} proposes swapping shifts with you on {date}.\n\nRespond here: {link}"],
        ],
        'shifts.swap_decided' => [
            'in_app' => ['subject' => 'Shift swap on {date}: {outcome}', 'body' => 'The shift swap on {date} was {outcome}.'],
            'email' => ['subject' => 'Shift swap on {date}: {outcome}', 'body' => "Hello {name}:\n\nAt {organization}, the shift swap on {date} was {outcome}.\n\nReview your schedule here: {link}"],
        ],
        'vacations.accumulation' => [
            'in_app' => ['subject' => '{employee} has accumulated vacation', 'body' => '{explanation}'],
            'email' => ['subject' => '{employee} has accumulated vacation', 'body' => "Hello {name}:\n\nAt {organization}, {employee} has vacation to take: {explanation}\n\nReview it here: {link}"],
        ],
        'integration.paused' => [
            'in_app' => ['subject' => 'The integration «{integration}» was paused', 'body' => 'The integration «{integration}» failed {failures} times in a row and was paused. Review its errors and reactivate it.'],
            'email' => ['subject' => 'The integration «{integration}» was paused', 'body' => "Hello {name}:\n\nAt {organization}, the integration «{integration}» failed {failures} times in a row and was paused. No data was lost: it synchronizes when reactivated.\n\nReview it here: {link}"],
        ],
        'remote_work.response_due' => [
            'in_app' => ['subject' => 'Answer the remote work request from {employee}', 'body' => 'The deadline to answer the remote work request from {employee} is {due_on}.'],
            'email' => ['subject' => 'Remote work request from {employee} is due on {due_on}', 'body' => "Hello {name}:\n\nAt {organization}, the deadline to answer the remote work request from {employee} is {due_on}.\n\nAnswer it here: {link}"],
        ],
        'help.article_review_due' => [
            'in_app' => ['subject' => 'Review “{title}”', 'body' => 'The help article “{title}” of your organization is due for review on {review_on}. It is marked for review and still visible.'],
            'email' => ['subject' => 'Time to review “{title}”', 'body' => "Hello {name}:\n\nAt {organization}, the help article “{title}” is due for review on {review_on}. It stays visible to its audience while you review it.\n\nReview it here: {link}"],
        ],
        'performance.review_assigned' => [
            'in_app' => ['subject' => 'Review of {evaluee} in “{cycle}”', 'body' => 'You have to review {evaluee} in the “{cycle}” cycle. Due: {due_on}.'],
            'email' => ['subject' => 'Review of {evaluee} in “{cycle}”', 'body' => "Hello {name}:\n\nAt {organization}, you have to review {evaluee} in the “{cycle}” cycle. It is due on {due_on}.\n\nStart here: {link}"],
        ],
        'performance.review_reminder' => [
            'in_app' => ['subject' => 'You have {pending} pending reviews', 'body' => 'In the “{cycle}” cycle you still have {pending} reviews to complete. Due: {due_on}.'],
            'email' => ['subject' => 'You have {pending} pending reviews', 'body' => "Hello {name}:\n\nAt {organization}, you still have {pending} reviews to complete in the “{cycle}” cycle. They are due on {due_on}.\n\nComplete them here: {link}"],
        ],
        'announcements.published' => [
            'in_app' => ['subject' => 'New post: {title}', 'body' => 'There is a new post for you: “{title}”.'],
            'email' => ['subject' => 'New post: {title}', 'body' => "Hello {name}:\n\nAt {organization} there is a new post for you: “{title}”.\n\nRead it here: {link}"],
        ],
        'announcements.published_email' => [
            'in_app' => ['subject' => 'New post: {title}', 'body' => 'There is a new post for you: “{title}”.'],
            'email' => ['subject' => 'New post: {title}', 'body' => "Hello {name}:\n\nAt {organization} there is a new post for you: “{title}”.\n\nRead it here: {link}"],
        ],
        'announcements.ack_required' => [
            'in_app' => ['subject' => 'Confirm you read: {title}', 'body' => 'You have an announcement to read and confirm: “{title}”.'],
            'email' => ['subject' => 'Confirm you read: {title}', 'body' => "Hello {name}:\n\nAt {organization} an announcement was published that you must read and confirm: “{title}”.\n\nConfirm it here: {link}"],
        ],
        'announcements.ack_reminder' => [
            'in_app' => ['subject' => 'Your confirmation is missing: {title}', 'body' => 'You have not confirmed reading “{title}” yet.'],
            'email' => ['subject' => 'Your confirmation is missing: {title}', 'body' => "Hello {name}:\n\nAt {organization} you have not confirmed reading the announcement “{title}” yet.\n\nConfirm it here: {link}"],
        ],
        'announcements.ack_escalated' => [
            'in_app' => ['subject' => '{employee} has not confirmed: {title}', 'body' => '{employee} has not confirmed reading “{title}” yet.'],
            'email' => ['subject' => '{employee} has not confirmed: {title}', 'body' => "Hello {name}:\n\nAt {organization}, {employee} has not confirmed reading the announcement “{title}” despite the reminder.\n\nSee the tracking here: {link}"],
        ],
        'announcements.event_cancelled' => [
            'in_app' => ['subject' => 'Event cancelled: {title}', 'body' => 'The event “{title}” was cancelled. Reason: {reason}.'],
            'email' => ['subject' => 'Event cancelled: {title}', 'body' => "Hello {name}:\n\nAt {organization} the event “{title}” you registered for was cancelled. Reason: {reason}.\n\nMore information: {link}"],
        ],
        'performance.results_published' => [
            'in_app' => ['subject' => 'Your results for “{cycle}” are published', 'body' => 'You can now see your results for the “{cycle}” cycle and acknowledge them.'],
            'email' => ['subject' => 'Your results for “{cycle}” are published', 'body' => "Hello {name}:\n\nAt {organization}, your results for the “{cycle}” cycle are published. Review and acknowledge them here: {link}"],
        ],
        'tickets.created' => [
            'in_app' => ['subject' => 'New request {number}: {subject}', 'body' => '{employee} sent a {category} request: {subject}.'],
            'email' => ['subject' => 'New request {number}: {subject}', 'body' => "Hi {name}:\n\nAt {organization}, {employee} sent request {number} ({category}): {subject}.\n\nHandle it here: {link}"],
        ],
        'tickets.replied' => [
            'in_app' => ['subject' => '{employee} replied to request {number}', 'body' => '{employee} added information to {number}: {subject}.'],
            'email' => ['subject' => '{employee} replied to request {number}', 'body' => "Hi {name}:\n\nAt {organization}, {employee} replied to request {number}: {subject}.\n\nReview it here: {link}"],
        ],
        'tickets.updated' => [
            'in_app' => ['subject' => 'Your request {number} changed', 'body' => '{number} · {subject}: {status}.'],
            'email' => ['subject' => 'Your request {number} changed', 'body' => "Hi {name}:\n\nAt {organization}, your request {number} ({subject}) is now: {status}.\n\nSee the details here: {link}"],
        ],
        'tickets.sla_warning' => [
            'in_app' => ['subject' => 'Request {number} is about to be overdue', 'body' => '{number} · {subject} is due on {due_at} (queue {queue}).'],
            'email' => ['subject' => 'Request {number} is about to be overdue', 'body' => "Hello {name}:\n\nAt {organization}, request {number} ({subject}) in queue {queue} is about to reach its deadline: {due_at}.\n\nHandle it here: {link}"],
        ],
        'tickets.sla_breached' => [
            'in_app' => ['subject' => 'Request {number} is overdue', 'body' => '{number} · {subject} was due on {due_at} (queue {queue}).'],
            'email' => ['subject' => 'Request {number} is overdue', 'body' => "Hello {name}:\n\nAt {organization}, request {number} ({subject}) in queue {queue} missed its deadline on {due_at} and was escalated.\n\nReview it here: {link}"],
        ],
        'tickets.auto_closed' => [
            'in_app' => ['subject' => 'Your request {number} was closed', 'body' => '{number} · {subject} was closed for lack of response. If you still need it, create a new one from the closed request.'],
            'email' => ['subject' => 'Your request {number} was closed', 'body' => "Hello {name}:\n\nAt {organization}, your request {number} ({subject}) was closed automatically because the deadline passed without a reply. If you still need it, create a new linked request from its detail: {link}"],
        ],
        'tickets.satisfaction' => [
            'in_app' => ['subject' => 'How did we do on {number}?', 'body' => 'Rate the service on your request {number}: {subject}.'],
            'email' => ['subject' => 'How did we do on {number}?', 'body' => "Hello {name}:\n\nAt {organization}, your request {number} ({subject}) is closed. Tell us how we did here: {link}"],
        ],
        'billing.invoice_issued' => [
            'in_app' => ['subject' => 'New GestiaHR invoice', 'body' => 'Invoice {number} for {total}, due on {due_on}.'],
            'email' => ['subject' => 'Your GestiaHR invoice {number}', 'body' => "Hi {name},\n\nWe issued electronic invoice {number} for {organization} for {total}, due on {due_on}.\n\nSee your account statement here: {link}"],
        ],
        'billing.due_soon' => [
            'in_app' => ['subject' => 'An invoice is due soon', 'body' => 'Invoice {number} for {total} is due on {due_on}.'],
            'email' => ['subject' => 'Your invoice {number} is due on {due_on}', 'body' => "Hi {name},\n\nInvoice {number} for {organization} for {total} is due on {due_on}. If you already paid, there is nothing to do.\n\nSee your account statement here: {link}"],
        ],
        'billing.overdue' => [
            'in_app' => ['subject' => 'You have an overdue invoice', 'body' => 'Invoice {number} for {total} was due on {due_on}. If it stays unpaid, the organization is suspended on {suspend_on}.'],
            'email' => ['subject' => 'Overdue invoice: {number}', 'body' => "Hi {name},\n\nInvoice {number} for {organization} for {total} was due on {due_on}. If it stays unpaid, the organization is suspended on {suspend_on}: nobody can work until it is settled, and the data is kept.\n\nSee your account statement here: {link}"],
        ],
        'payslips.published' => [
            'in_app' => ['subject' => 'Your {period} payslip is available', 'body' => 'You can now view and download your {period} payslip in your portal.'],
            'email' => ['subject' => 'Your {period} payslip is available', 'body' => "Hello {name}:\n\nAt {organization}, your {period} payslip is now in your portal.\n\nSee it here: {link}"],
        ],
        'payslips.acknowledgement_pending' => [
            'in_app' => ['subject' => 'Confirm receipt of your {period} payslip', 'body' => 'Your company asks you to confirm you received your {period} payslip.'],
            'email' => ['subject' => 'Confirm receipt of your {period} payslip', 'body' => "Hello {name}:\n\nAt {organization}, please confirm receipt of your {period} payslip.\n\nConfirm it here: {link}"],
        ],
        'payroll.obligation_due' => [
            'in_app' => ['subject' => '{obligation} for {company} is due soon', 'body' => '{obligation} for {company} is due on {due_on}.'],
            'email' => ['subject' => '{obligation} for {company} is due soon', 'body' => "Hello {name}:\n\nAt {organization}, {obligation} for {company} is due on {due_on}. Check the obligations board: {link}"],
        ],
        'payroll.obligation_overdue' => [
            'in_app' => ['subject' => '{obligation} for {company} is overdue', 'body' => '{obligation} for {company} was due on {due_on} and is not marked as met.'],
            'email' => ['subject' => '{obligation} for {company} is overdue', 'body' => "Hello {name}:\n\nAt {organization}, {obligation} for {company} was due on {due_on} and is not marked as met. Check it here: {link}"],
        ],
        'payroll.legal_update' => [
            'in_app' => ['subject' => 'Regulatory update: {title}', 'body' => 'Effective from {valid_from} ({legal_source}). See the details in Legal parameters.'],
            'email' => ['subject' => 'Regulatory update: {title}', 'body' => "Hello {name}:\n\nA legal parameter update that applies to {organization} was published: {title}, effective from {valid_from} ({legal_source}).\n\nSee the details here: {link}"],
        ],
        'payroll.legal_update_open_period' => [
            'in_app' => ['subject' => 'Regulatory update in an open period', 'body' => '{title}, effective from {valid_from}, affects {open_periods} open payroll period(s). Simulate before closing.'],
            'email' => ['subject' => 'Regulatory update in an open period: {title}', 'body' => "Hello {name}:\n\n{title} ({legal_source}) was published, effective from {valid_from}. It affects {open_periods} open payroll period(s) of {organization}: simulate the difference before closing. Closed periods are not recalculated.\n\nSee the details here: {link}"],
        ],
        'limits.warning' => [
            'in_app' => ['subject' => 'You are close to a plan limit', 'body' => '{metric}: {current} of {limit} ({percent}%). Check your usage before reaching the cap.'],
            'email' => ['subject' => 'Your organization is close to a plan limit', 'body' => "Hi {name},\n\nAt {organization}, {metric} is at {current} of {limit} ({percent}%). Once the cap is reached, new additions or uploads will be blocked; everything already stored keeps working.\n\nCheck your usage and how to raise it here: {link}"],
        ],
        'sst.incident_reported' => [
            'in_app' => ['subject' => 'New OHS report {number}', 'body' => '{kind} reported ({number}). Review and classify it.'],
            'email' => ['subject' => 'New OHS report {number}', 'body' => "Hi {name},\n\n{kind} was reported as {number} at {organization}. Review and classify it here: {link}"],
        ],
        'sst.investigation_assigned' => [
            'in_app' => ['subject' => 'You were assigned investigation {number}', 'body' => 'You are responsible for investigating incident {number}.'],
            'email' => ['subject' => 'You were assigned investigation {number}', 'body' => "Hi {name},\n\nYou were assigned the investigation of incident {number} at {organization}. See it here: {link}"],
        ],
        'sst.corrective_action_overdue' => [
            'in_app' => ['subject' => 'Corrective action overdue', 'body' => 'The action "{description}" was due on {due_on} and is not done.'],
            'email' => ['subject' => 'Corrective action overdue', 'body' => "Hi {name},\n\nThe corrective action \"{description}\" was due on {due_on} and is not done. Review it here: {link}"],
        ],
        'sst.corrective_action_escalated' => [
            'in_app' => ['subject' => 'Corrective action escalated', 'body' => 'The action "{description}" is {days} days overdue (due {due_on}).'],
            'email' => ['subject' => 'Corrective action escalated', 'body' => "Hi {name},\n\nThe corrective action \"{description}\" is {days} days overdue since {due_on} and was escalated. Review it here: {link}"],
        ],
        'sst.exam_expiring' => [
            'in_app' => ['subject' => 'Occupational medical exam expiring', 'body' => 'The exam of {employee} expires on {due_on}.'],
            'email' => ['subject' => 'Occupational medical exam expiring', 'body' => "Hi {name},\n\nThe occupational medical exam of {employee} expires on {due_on}. Schedule it here: {link}"],
        ],
        'sst.meeting_called' => [
            'in_app' => ['subject' => 'OHS committee meeting called', 'body' => '{kind} committee meeting on {date}.'],
            'email' => ['subject' => 'OHS committee meeting called', 'body' => "Hi {name},\n\nA {kind} OHS committee meeting was called for {date}. See the agenda here: {link}"],
        ],
        'sst.vacancy_proposed' => [
            'in_app' => ['subject' => 'Vacancy proposed in the OHS committee', 'body' => '{employee}: {reason}'],
            'email' => ['subject' => 'Vacancy proposed in the OHS committee', 'body' => "Hi {name},\n\nA vacancy is proposed for {employee} in the OHS committee: {reason}. Review it here: {link}"],
        ],
        'limits.reached' => [
            'in_app' => ['subject' => 'You reached a plan limit', 'body' => '{metric}: {current} of {limit}. New additions or uploads are blocked until you upgrade the plan or free up space.'],
            'email' => ['subject' => 'Your organization reached a plan limit', 'body' => "Hi {name},\n\nAt {organization}, {metric} reached {current} of {limit}. New additions or uploads of that kind are now blocked; everything already recorded is still available.\n\nUpgrade the plan or add an add-on here: {link}"],
        ],
        'onboarding.task_overdue' => [
            'in_app' => ['subject' => 'Overdue onboarding task: {title}', 'body' => 'The task “{title}” for {employee}\'s onboarding has been overdue for {days} days.'],
            'email' => ['subject' => 'Overdue onboarding task: {title}', 'body' => "Hello {name}:\n\nAt {organization}, the task “{title}” for {employee}'s onboarding has been overdue for {days} days. Complete it here: {link}"],
        ],
        'onboarding.task_escalated' => [
            'in_app' => ['subject' => 'Onboarding behind schedule: {employee}', 'body' => 'The task “{title}” for {employee}\'s onboarding is still incomplete {days} days after its due date.'],
            'email' => ['subject' => 'Onboarding behind schedule: {employee}', 'body' => "Hello {name}:\n\nAt {organization}, the task “{title}” for {employee}'s onboarding is still incomplete {days} days after its due date.\n\nReview the process here: {link}"],
        ],
        'onboarding.probation_review' => [
            'in_app' => ['subject' => 'Review {employee}\'s probation period', 'body' => '{employee}\'s probation period ends on {ends_on}. Complete the review and your recommendation.'],
            'email' => ['subject' => 'Review {employee}\'s probation period', 'body' => "Hello {name}:\n\nAt {organization}, {employee}'s probation period ends on {ends_on}. Complete the review and your recommendation here: {link}"],
        ],
        'onboarding.probation_to_decide' => [
            'in_app' => ['subject' => 'Probation decision pending: {employee}', 'body' => '{employee}\'s manager submitted the probation review (ends {ends_on}) recommending: {recommendation}.'],
            'email' => ['subject' => 'Probation decision pending: {employee}', 'body' => "Hello {name}:\n\nAt {organization}, {employee}'s manager submitted the probation review (ends {ends_on}) recommending: {recommendation}.\n\nRecord the decision here: {link}"],
        ],
        'one_on_ones.commitment_overdue' => [
            'in_app' => ['subject' => 'Overdue commitment: {commitment}', 'body' => 'The commitment “{commitment}” from your 1:1 was due on {due_on}.'],
            'email' => ['subject' => 'Overdue commitment: {commitment}', 'body' => "Hello {name}:\n\nAt {organization}, the commitment “{commitment}” from your 1:1 was due on {due_on}.\n\nReview it here: {link}"],
        ],
        'one_on_ones.reminder' => [
            'in_app' => ['subject' => 'Schedule your 1:1 with {person}', 'body' => 'It has been {days} days without a 1:1 with {person}.'],
            'email' => ['subject' => 'Schedule your 1:1 with {person}', 'body' => "Hello {name}:\n\nAt {organization}, it has been {days} days without a 1:1 with {person}. Schedule it here: {link}"],
        ],
        'feedback.requested' => [
            'in_app' => ['subject' => '{requester} asks for your feedback', 'body' => '{requester} asks for your feedback about {about}.'],
            'email' => ['subject' => '{requester} asks for your feedback', 'body' => "Hello {name}:\n\nAt {organization}, {requester} asks for your feedback about {about}.\n\nReply here: {link}"],
        ],
        'feedback.received' => [
            'in_app' => ['subject' => 'You received feedback', 'body' => '{author} left you feedback.'],
        ],
        'benefit.enrollment_decided' => [
            'in_app' => ['subject' => 'Your enrollment in {benefit}: {decision}', 'body' => 'Your enrollment in the benefit {benefit} was {decision}.'],
            'email' => ['subject' => 'Your enrollment in {benefit}: {decision}', 'body' => "Hi {name}:\n\nYour enrollment in the benefit {benefit} was {decision} at {organization}.\n\nSee it here: {link}"],
        ],
        'recognition.received' => [
            'in_app' => ['subject' => '{giver} recognized {recipients}', 'body' => '{giver} recognized {recipients} for {value}.'],
            'email' => ['subject' => '{giver} recognized {recipients}', 'body' => "Hi {name}:\n\nAt {organization}, {giver} recognized {recipients} for {value}.\n\nSee it here: {link}"],
        ],
        'recognition.hidden' => [
            'in_app' => ['subject' => 'Your recognition was hidden', 'body' => 'HR hid your recognition from the wall: “{reason}”.'],
        ],
        'asset.assigned' => [
            'in_app' => ['subject' => 'You have an asset assigned: {asset}', 'body' => 'Sign the handover record for {asset} in My assets.'],
            'email' => ['subject' => 'You have an asset assigned: {asset}', 'body' => "Hello {name}:\n\nSign the handover record for {asset} in My assets.\n\nSee it here: {link}"],
        ],
        'ppe.delivery_to_sign' => [
            'in_app' => ['subject' => 'PPE delivery to sign', 'body' => 'Sign the protective equipment delivery of {date}.'],
        ],
        'expense.submitted' => [
            'in_app' => ['subject' => 'Expense report {number} to approve', 'body' => '{employee} submitted expense report {number}.'],
            'email' => ['subject' => 'Expense report {number} to approve', 'body' => "Hello {name}:\n\n{employee} submitted expense report {number}.\n\nSee it here: {link}"],
        ],
        'expense.decided' => [
            'in_app' => ['subject' => 'Your expense report {number}: {decision}', 'body' => 'Your expense report {number} was {decision}.'],
            'email' => ['subject' => 'Your expense report {number}: {decision}', 'body' => "Hello {name}:\n\nYour expense report {number} was {decision}.\n\nSee it here: {link}"],
        ],
        'advance.requested' => [
            'in_app' => ['subject' => 'Travel advance to approve', 'body' => '{employee} requested an advance to travel to {destination}.'],
            'email' => ['subject' => 'Travel advance to approve', 'body' => "Hello {name}:\n\n{employee} requested an advance to travel to {destination}.\n\nSee it here: {link}"],
        ],
        'advance.decided' => [
            'in_app' => ['subject' => 'Your travel advance: {decision}', 'body' => 'Your travel advance was {decision}.'],
            'email' => ['subject' => 'Your travel advance: {decision}', 'body' => "Hello {name}:\n\nYour travel advance was {decision}.\n\nSee it here: {link}"],
        ],
        'advance.overdue' => [
            'in_app' => ['subject' => 'Overdue travel advance', 'body' => 'The advance of {employee} was due for settlement on {date}.'],
            'email' => ['subject' => 'Overdue travel advance', 'body' => "Hello {name}:\n\nThe advance of {employee} was due for settlement on {date}.\n\nSee it here: {link}"],
        ],
    ],
    'subject_types' => [
        'report_run' => 'report run',
        'report_definition' => 'report',
        'sst_incident' => 'OHS incident',
        'corrective_action' => 'corrective action',
        'occupational_exam' => 'medical exam',
        'sst_committee_meeting' => 'committee meeting',
        'sst_committee' => 'OHS committee',
        'asset_assignment' => 'asset',
        'ppe_delivery' => 'PPE delivery',
        'expense_report' => 'expense report',
        'expense_advance' => 'travel advance',
        'benefit_enrollment' => 'benefit',
        'recognition' => 'recognition',
        'vacation_request' => 'vacation',
        'permission_request' => 'leave',
        'overtime_request' => 'overtime',
        'expense_report' => 'expenses',
        'job_requisition' => 'job requisition',
        'position_request' => 'new position',
        'compensation_change' => 'compensation change',
        'shift_swap' => 'shift swap',
        'certificate_request' => 'certificate',
        'other' => 'request',
    ],
    'invalid_variables' => 'Variables not allowed: :vars. Use only: :allowed.',
    'unknown_category' => 'Unknown notification type.',
    'mandatory_in_app' => 'This notification is mandatory and cannot be turned off in the app.',
    'template_exists' => 'A template for that notification, channel and language already exists.',
    'unsupported_channel' => 'That channel is not available yet.',
    // NOT-5 · Mensajes directos por SMS y WhatsApp (variables entre llaves).
    'messages' => [
        'people.bank_account_requested' => [
            'sms' => '{organization}: the account ending in {last4} was registered for your payments. If you did not request it, tell HR.',
            'whatsapp' => '{organization}: the account ending in {last4} was registered for your payments. If you did not request it, tell HR.',
        ],
        'people.bank_account_changed' => [
            'sms' => '{organization}: your payments will go to the account ending in {last4}. If you did not request it, tell HR.',
            'whatsapp' => '{organization}: your payments will go to the account ending in {last4}. If you did not request it, tell HR.',
        ],
        'identity.login_code' => [
            'sms' => 'GestiaHR: your sign-in code is {code}. It expires in {minutes} minutes. Do not share it.',
            'whatsapp' => 'GestiaHR: your sign-in code is {code}. It expires in {minutes} minutes. Do not share it.',
        ],
        'identity.activation_code' => [
            'sms' => 'GestiaHR: your account activation code is {code}. It expires in {hours} hours. Sign in with your ID document and this code.',
            'whatsapp' => 'GestiaHR: your account activation code is {code}. It expires in {hours} hours. Sign in with your ID document and this code.',
        ],
        'whatsapp.approval_requested' => [
            'sms' => '{organization}: {requester} requests vacation from {from} to {to} ({days} days). Reply YES {code} to approve or NO {code} and the reason to reject.',
            'whatsapp' => '{organization}: {requester} requests vacation from {from} to {to} ({days} days). Reply YES {code} to approve or NO {code} and the reason to reject.',
        ],
        'notifications.notice' => [
            'sms' => '{organization}: {title}. Sign in to see it: {link}',
            'whatsapp' => '{organization}: {title}. Sign in to see it: {link}',
        ],
    ],
    'approval_only_whatsapp' => 'Only WhatsApp templates need the provider\'s approval.',
    'approval_reset' => 'The template changed and must be approved again before it is used on WhatsApp.',
    'sender' => [
        'invalid_address' => 'Enter a valid sender email.',
        'nothing_to_verify' => 'The organization uses the platform sender: there is nothing to verify.',
        'already_verified' => 'The sender is already verified.',
    ],
    'bounce' => [
        'nothing_to_clear' => 'This delivery has no bounced address to reactivate.',
        'invalid_signature' => 'The provider signature is not valid.',
    ],
    // NOT-4 · El aviso push solo invita a abrir la aplicación (RN-NOT-02).
    'push' => ['title' => 'New in :organization', 'body' => 'You have a new notice. Open it in GestiaHR.'],
];
