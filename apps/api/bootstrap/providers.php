<?php

use App\Modules\Absences\AbsencesServiceProvider;
use App\Modules\Ai\AiServiceProvider;
use App\Modules\Alerts\AlertsServiceProvider;
use App\Modules\Analytics\AnalyticsServiceProvider;
use App\Modules\Assets\AssetsServiceProvider;
use App\Modules\Attendance\AttendanceServiceProvider;
use App\Modules\Audit\AuditServiceProvider;
use App\Modules\Benefits\BenefitsServiceProvider;
use App\Modules\Careers\CareersServiceProvider;
use App\Modules\Certificates\CertificatesServiceProvider;
use App\Modules\Communications\CommunicationsServiceProvider;
use App\Modules\Compensation\CompensationServiceProvider;
use App\Modules\Compliance\ComplianceServiceProvider;
use App\Modules\Contracts\ContractsServiceProvider;
use App\Modules\CoreHR\CoreHRServiceProvider;
use App\Modules\Documents\DocumentsServiceProvider;
use App\Modules\Expenses\ExpensesServiceProvider;
use App\Modules\Grievances\GrievancesServiceProvider;
use App\Modules\HelpCenter\HelpCenterServiceProvider;
use App\Modules\Helpdesk\HelpdeskServiceProvider;
use App\Modules\Identity\IdentityServiceProvider;
use App\Modules\Imports\ImportsServiceProvider;
use App\Modules\Integrations\IntegrationsServiceProvider;
use App\Modules\Learning\LearningServiceProvider;
use App\Modules\Notifications\NotificationsServiceProvider;
use App\Modules\Offboarding\OffboardingServiceProvider;
use App\Modules\Onboarding\OnboardingServiceProvider;
use App\Modules\Organization\OrganizationServiceProvider;
use App\Modules\Partners\PartnersServiceProvider;
use App\Modules\Payroll\PayrollServiceProvider;
use App\Modules\Performance\PerformanceServiceProvider;
use App\Modules\Platform\PlatformServiceProvider;
use App\Modules\Privacy\PrivacyServiceProvider;
use App\Modules\PublicApi\PublicApiServiceProvider;
use App\Modules\Recognitions\RecognitionsServiceProvider;
use App\Modules\Recruiting\RecruitingServiceProvider;
use App\Modules\Reports\ReportsServiceProvider;
use App\Modules\Scheduling\SchedulingServiceProvider;
use App\Modules\SelfService\SelfServiceServiceProvider;
use App\Modules\Settings\SettingsServiceProvider;
use App\Modules\Sst\SstServiceProvider;
use App\Modules\Surveys\SurveysServiceProvider;
use App\Modules\Timesheets\TimesheetsServiceProvider;
use App\Modules\Unions\UnionsServiceProvider;
use App\Modules\Vacations\VacationsServiceProvider;
use App\Modules\WhatsApp\WhatsAppServiceProvider;
use App\Modules\WhiteLabel\WhiteLabelServiceProvider;
use App\Modules\Workflow\WorkflowServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    IdentityServiceProvider::class,
    OrganizationServiceProvider::class,
    AuditServiceProvider::class,
    WorkflowServiceProvider::class,
    NotificationsServiceProvider::class,
    SettingsServiceProvider::class,
    ContractsServiceProvider::class,
    ReportsServiceProvider::class,
    AnalyticsServiceProvider::class,
    PlatformServiceProvider::class,
    AbsencesServiceProvider::class,
    ImportsServiceProvider::class,
    IntegrationsServiceProvider::class,
    CoreHRServiceProvider::class,
    VacationsServiceProvider::class,
    SelfServiceServiceProvider::class,
    CertificatesServiceProvider::class,
    HelpdeskServiceProvider::class,
    PartnersServiceProvider::class,
    HelpCenterServiceProvider::class,
    AiServiceProvider::class,
    AlertsServiceProvider::class,
    DocumentsServiceProvider::class,
    PayrollServiceProvider::class,
    SchedulingServiceProvider::class,
    TimesheetsServiceProvider::class,
    PerformanceServiceProvider::class,
    OnboardingServiceProvider::class,
    OffboardingServiceProvider::class,
    RecruitingServiceProvider::class,
    CareersServiceProvider::class,
    AttendanceServiceProvider::class,
    LearningServiceProvider::class,
    CompensationServiceProvider::class,
    CommunicationsServiceProvider::class,
    SurveysServiceProvider::class,
    GrievancesServiceProvider::class,
    BenefitsServiceProvider::class,
    SstServiceProvider::class,
    AssetsServiceProvider::class,
    ExpensesServiceProvider::class,
    RecognitionsServiceProvider::class,
    ComplianceServiceProvider::class,
    UnionsServiceProvider::class,
    PrivacyServiceProvider::class,
    PublicApiServiceProvider::class,
    WhiteLabelServiceProvider::class,
    WhatsAppServiceProvider::class,
];
