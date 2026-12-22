<?php

namespace Tests\Support\Isolation;

use App\Modules\Absences\Infrastructure\Models\AbsenceRequest;
use App\Modules\Absences\Infrastructure\Models\AbsenceSubsidyCase;
use App\Modules\Absences\Infrastructure\Models\AbsenceType;
use App\Modules\Ai\Infrastructure\Models\AiInteraction;
use App\Modules\Ai\Infrastructure\Models\AiSuggestion;
use App\Modules\Analytics\Infrastructure\Models\AnalyticsSavedView;
use App\Modules\Assets\Infrastructure\Models\Asset;
use App\Modules\Assets\Infrastructure\Models\AssetAssignment;
use App\Modules\Assets\Infrastructure\Models\PpeItem;
use App\Modules\Assets\Infrastructure\Models\PpeRequirement;
use App\Modules\Attendance\Infrastructure\Models\AttendanceAllowedNetwork;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCorrectionRequest;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDevice;
use App\Modules\Attendance\Infrastructure\Models\AttendanceGeofence;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Modules\Attendance\Infrastructure\Models\AttendanceUnmatchedPunch;
use App\Modules\Benefits\Infrastructure\Models\Benefit;
use App\Modules\Benefits\Infrastructure\Models\BenefitEnrollment;
use App\Modules\Benefits\Infrastructure\Models\BenefitEnrollmentWindow;
use App\Modules\Careers\Infrastructure\Models\DevelopmentPlan;
use App\Modules\Careers\Infrastructure\Models\DevelopmentPlanAction;
use App\Modules\Careers\Infrastructure\Models\PotentialQuestionnaire;
use App\Modules\Certificates\Infrastructure\Models\CertificateRequest;
use App\Modules\Communications\Infrastructure\Models\Announcement;
use App\Modules\Compensation\Infrastructure\Models\PayEquityReport;
use App\Modules\Compensation\Infrastructure\Models\PayEquityReportLine;
use App\Modules\Compensation\Infrastructure\Models\SalaryPolicy;
use App\Modules\Compensation\Infrastructure\Models\SalaryPolicyCommunication;
use App\Modules\Contracts\Infrastructure\Models\Contract;
use App\Modules\Contracts\Infrastructure\Models\ContractAddendum;
use App\Modules\Contracts\Infrastructure\Models\ContractRenewalBatch;
use App\Modules\CoreHR\Infrastructure\Models\BankAccount;
use App\Modules\CoreHR\Infrastructure\Models\Compensation;
use App\Modules\CoreHR\Infrastructure\Models\CompensationChange;
use App\Modules\CoreHR\Infrastructure\Models\Dependent;
use App\Modules\CoreHR\Infrastructure\Models\Employment;
use App\Modules\CoreHR\Infrastructure\Models\HealthProvider;
use App\Modules\CoreHR\Infrastructure\Models\HealthRegime;
use App\Modules\CoreHR\Infrastructure\Models\InsuranceCoverage;
use App\Modules\CoreHR\Infrastructure\Models\InsurancePolicy;
use App\Modules\CoreHR\Infrastructure\Models\LifeInsuranceBeneficiary;
use App\Modules\CoreHR\Infrastructure\Models\PensionAffiliation;
use App\Modules\CoreHR\Infrastructure\Models\Person;
use App\Modules\CoreHR\Infrastructure\Models\PersonnelAction;
use App\Modules\Documents\Infrastructure\Models\Document;
use App\Modules\Documents\Infrastructure\Models\DocumentCategory;
use App\Modules\Documents\Infrastructure\Models\DocumentRequest;
use App\Modules\Documents\Infrastructure\Models\DocumentTemplate;
use App\Modules\Documents\Infrastructure\Models\SignatureRequest;
use App\Modules\Expenses\Infrastructure\Models\ExpenseCategory;
use App\Modules\Expenses\Infrastructure\Models\ExpenseReport;
use App\Modules\Expenses\Infrastructure\Models\TravelAdvance;
use App\Modules\Grievances\Infrastructure\Models\ComplaintChannel;
use App\Modules\Grievances\Infrastructure\Models\DisciplinaryCase;
use App\Modules\Grievances\Infrastructure\Models\DisciplinaryFaultType;
use App\Modules\HelpCenter\Infrastructure\Models\HelpOrgArticle;
use App\Modules\HelpCenter\Infrastructure\Models\KbCategory;
use App\Modules\Helpdesk\Infrastructure\Models\SlaPolicy;
use App\Modules\Helpdesk\Infrastructure\Models\Ticket;
use App\Modules\Helpdesk\Infrastructure\Models\TicketCategory;
use App\Modules\Helpdesk\Infrastructure\Models\TicketQueue;
use App\Modules\Helpdesk\Infrastructure\Models\TicketResponseTemplate;
use App\Modules\Identity\Infrastructure\Models\ApiToken;
use App\Modules\Identity\Infrastructure\Models\SsoConnection;
use App\Modules\Identity\Infrastructure\Models\SupportAccessGrant;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Imports\Infrastructure\Models\SetupChecklistItem;
use App\Modules\Imports\Infrastructure\Models\TenantCountryPack;
use App\Modules\Integrations\Infrastructure\Models\CalendarLink;
use App\Modules\Integrations\Infrastructure\Models\Integration;
use App\Modules\Learning\Infrastructure\Models\Certificate;
use App\Modules\Learning\Infrastructure\Models\Course;
use App\Modules\Learning\Infrastructure\Models\Enrollment;
use App\Modules\Notifications\Infrastructure\Models\Notification;
use App\Modules\Notifications\Infrastructure\Models\NotificationDelivery;
use App\Modules\Notifications\Infrastructure\Models\PushDevice;
use App\Modules\Offboarding\Infrastructure\Models\OffboardingProcess;
use App\Modules\Onboarding\Infrastructure\Models\PreboardingSubmission;
use App\Modules\Onboarding\Infrastructure\Models\ProbationReview;
use App\Modules\Organization\Infrastructure\Models\DirectoryEmployment;
use App\Modules\Organization\Infrastructure\Models\EmploymentCostDistribution;
use App\Modules\Organization\Infrastructure\Models\HeadcountBudget;
use App\Modules\Organization\Infrastructure\Models\HeadcountPlanLine;
use App\Modules\Organization\Infrastructure\Models\JobProfile;
use App\Modules\Organization\Infrastructure\Models\LegalEntity;
use App\Modules\Organization\Infrastructure\Models\OrgUnit;
use App\Modules\Organization\Infrastructure\Models\OrgUnitType;
use App\Modules\Organization\Infrastructure\Models\Position;
use App\Modules\Organization\Infrastructure\Models\PositionRequest;
use App\Modules\Partners\Infrastructure\Models\PartnerAccessGrant;
use App\Modules\Payroll\Infrastructure\Models\AccountingAccount;
use App\Modules\Payroll\Infrastructure\Models\AccountingExport;
use App\Modules\Payroll\Infrastructure\Models\AccountingExportTemplate;
use App\Modules\Payroll\Infrastructure\Models\BankFileTemplate;
use App\Modules\Payroll\Infrastructure\Models\ContractorEngagement;
use App\Modules\Payroll\Infrastructure\Models\ContractorWithholdingSuspension;
use App\Modules\Payroll\Infrastructure\Models\CtsDeposit;
use App\Modules\Payroll\Infrastructure\Models\FifthCategoryLedgerEntry;
use App\Modules\Payroll\Infrastructure\Models\PayrollPaymentBatch;
use App\Modules\Payroll\Infrastructure\Models\PayrollPeriod;
use App\Modules\Payroll\Infrastructure\Models\PayrollRun;
use App\Modules\Payroll\Infrastructure\Models\PayrollRunAnomaly;
use App\Modules\Payroll\Infrastructure\Models\PayrollRunEmployment;
use App\Modules\Payroll\Infrastructure\Models\PayrollRunLine;
use App\Modules\Payroll\Infrastructure\Models\PayrollVarianceThreshold;
use App\Modules\Payroll\Infrastructure\Models\Payslip;
use App\Modules\Payroll\Infrastructure\Models\ProfitSharingDistribution;
use App\Modules\Payroll\Infrastructure\Models\SalaryAdvance;
use App\Modules\Payroll\Infrastructure\Models\Settlement;
use App\Modules\Payroll\Infrastructure\Models\StatutoryFiling;
use App\Modules\Payroll\Infrastructure\Models\WithholdingCertificate;
use App\Modules\Performance\Infrastructure\Models\CalibrationSession;
use App\Modules\Performance\Infrastructure\Models\EmploymentSkill;
use App\Modules\Performance\Infrastructure\Models\FeedbackRequest;
use App\Modules\Performance\Infrastructure\Models\GoalCycle;
use App\Modules\Performance\Infrastructure\Models\OneOnOneItem;
use App\Modules\Performance\Infrastructure\Models\OneOnOneMeeting;
use App\Modules\Privacy\Infrastructure\Models\Consent;
use App\Modules\Privacy\Infrastructure\Models\ConsentText;
use App\Modules\Privacy\Infrastructure\Models\DataBank;
use App\Modules\Privacy\Infrastructure\Models\DataProcessor;
use App\Modules\Privacy\Infrastructure\Models\ImpactAssessment;
use App\Modules\Privacy\Infrastructure\Models\LegalHold;
use App\Modules\Privacy\Infrastructure\Models\PrivacyOfficer;
use App\Modules\Privacy\Infrastructure\Models\ProcessingPurpose;
use App\Modules\Privacy\Infrastructure\Models\RetentionRun;
use App\Modules\Recognitions\Infrastructure\Models\CompanyValue;
use App\Modules\Recognitions\Infrastructure\Models\Recognition;
use App\Modules\Recognitions\Infrastructure\Models\RecognitionBadge;
use App\Modules\Recognitions\Infrastructure\Models\RecognitionComment;
use App\Modules\Recruiting\Infrastructure\Models\Candidate;
use App\Modules\Recruiting\Infrastructure\Models\JobRequisition;
use App\Modules\Reports\Infrastructure\Models\ReportRun;
use App\Modules\Settings\Infrastructure\Models\Catalog;
use App\Modules\Settings\Infrastructure\Models\CatalogItem;
use App\Modules\Settings\Infrastructure\Models\CustomFieldDefinition;
use App\Modules\Settings\Infrastructure\Models\TenantSetting;
use App\Modules\Sst\Infrastructure\Models\SstCommitteeMember;
use App\Modules\Sst\Infrastructure\Models\SstInspectionFinding;
use App\Modules\Sst\Infrastructure\Models\SstProgram;
use App\Modules\Sst\Infrastructure\Models\SstProgramActivity;
use App\Modules\Surveys\Infrastructure\Models\Survey;
use App\Modules\Timesheets\Infrastructure\Models\Timesheet;
use App\Modules\Vacations\Infrastructure\Models\VacationScheduleLine;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppConversation;
use App\Modules\WhiteLabel\Infrastructure\Models\TenantDomain;
use App\Modules\Workflow\Infrastructure\Models\AutomationRule;
use App\Modules\Workflow\Infrastructure\Models\AutomationRun;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityFixtures;
use Tests\TestCase;

/**
 * TEN-4 · Prueba automática de aislamiento sobre todos los endpoints.
 *
 * Recorre las operaciones de api/openapi.yaml que tienen ruta registrada en
 * Laravel y, con credenciales de la organización B, intenta leer, modificar,
 * listar y buscar recursos creados en la organización A.
 *
 * Un endpoint nuevo queda cubierto sin escribir una prueba: basta con que su
 * modelo Eloquent use HasFactory y se ubique por convención en
 * App\Modules\{Modulo}\Infrastructure\Models\{Esquema}. Si el harness no puede
 * sembrar el recurso, el endpoint se informa como «no cubierto» y la prueba falla.
 */
final class CrossTenantHarness
{
    /** @var array<string, class-string<Model>> Excepciones a la convención: esquema OpenAPI => modelo */
    public const MODEL_OVERRIDES = [
        // API-5 · Revocar la conexión de un asistente: el token de otra organización no existe.
        '/mcp/authorizations/{id}/revoke' => ApiToken::class,
        // ENC-3 · «Mis encuestas»: el formulario de una encuesta de otra organización no existe.
        '/me/surveys/{id}' => Survey::class,
        // SST-3 · SST-6 · SST-7 · Hallazgos, plan anual y miembros del comité (rutas sin GET propio del recurso).
        '/sst/inspection-findings/{id}/photo' => SstInspectionFinding::class,
        '/sst/inspection-findings/{id}/corrective-action' => SstInspectionFinding::class,
        '/sst/programs/{id}' => SstProgram::class,
        '/sst/programs/{id}/activities' => SstProgram::class,
        '/sst/programs/{id}/approve' => SstProgram::class,
        '/sst/program-activities/{id}/complete' => SstProgramActivity::class,
        '/sst/committee-members/{id}/declare-vacancy' => SstCommitteeMember::class,
        // BNF · REC · Rutas propias de beneficios y reconocimientos.
        '/benefits/{id}/restore' => Benefit::class,
        '/benefit-enrollment-windows/{id}/archive' => BenefitEnrollmentWindow::class,
        '/employments/{employment_id}/benefits' => Employment::class,
        '/employments/{employment_id}/benefit-eligibility' => Employment::class,
        '/me/benefit-enrollments/{id}/cancel' => BenefitEnrollment::class,
        '/company-values/{id}' => CompanyValue::class,
        '/company-values/{id}/activate' => CompanyValue::class,
        '/company-values/{id}/deactivate' => CompanyValue::class,
        '/recognition-badges/{id}' => RecognitionBadge::class,
        '/recognition-badges/{id}/activate' => RecognitionBadge::class,
        '/recognition-badges/{id}/deactivate' => RecognitionBadge::class,
        '/recognitions/{id}/reactions' => Recognition::class,
        '/recognitions/{id}/reactions/{kind}' => Recognition::class,
        // PRI · WLB · Rutas de privacidad y marca blanca sin GET propio del recurso.
        '/branding/domains/{id}' => TenantDomain::class,
        '/branding/domains/{id}/make-primary' => TenantDomain::class,
        '/branding/domains/{id}/verify' => TenantDomain::class,
        '/me/privacy/consents/{id}/revoke' => Consent::class,
        '/privacy/consent-texts/{id}' => ConsentText::class,
        '/privacy/consent-texts/{id}/publish' => ConsentText::class,
        '/privacy/data-banks/{id}' => DataBank::class,
        '/privacy/data-banks/{id}/cancel' => DataBank::class,
        '/privacy/data-banks/{id}/register' => DataBank::class,
        '/privacy/impact-assessments/{id}' => ImpactAssessment::class,
        '/privacy/impact-assessments/{id}/approve' => ImpactAssessment::class,
        '/privacy/impact-assessments/{id}/new-version' => ImpactAssessment::class,
        '/privacy/impact-assessments/{id}/reject' => ImpactAssessment::class,
        '/privacy/impact-assessments/{id}/submit' => ImpactAssessment::class,
        '/privacy/legal-holds/{id}/release' => LegalHold::class,
        '/privacy/officers/{id}/end' => PrivacyOfficer::class,
        '/privacy/processors/{id}' => DataProcessor::class,
        '/privacy/processors/{id}/end' => DataProcessor::class,
        '/privacy/purposes/{id}' => ProcessingPurpose::class,
        '/privacy/retention-runs/{id}' => RetentionRun::class,
        '/privacy/retention-runs/{id}/approve' => RetentionRun::class,
        '/privacy/people/{person_id}/access-log' => Person::class,
        '/privacy/people/{person_id}/anonymize' => Person::class,
        '/recognitions/{id}/comments' => Recognition::class,
        '/recognition-comments/{id}/hide' => RecognitionComment::class,
        '/employments/{employment_id}/recognitions' => Employment::class,
        // LMS-2 a LMS-6 · Portal de aprendizaje y certificados: solo las inscripciones y certificados propios o del alcance.
        '/me/enrollments/{id}' => Enrollment::class,
        '/me/enrollments/{id}/start' => Enrollment::class,
        '/me/enrollments/{id}/lessons/{lesson_id}/progress' => Enrollment::class,
        '/me/enrollments/{id}/lessons/{lesson_id}/content' => Enrollment::class,
        '/me/enrollments/{id}/attempts' => Enrollment::class,
        '/me/enrollments/{id}/attempts/{attempt_id}/submit' => Enrollment::class,
        '/me/courses/{course_id}/enroll' => Course::class,
        '/employments/{employment_id}/learning' => Enrollment::class,
        '/certificates/{id}/revoke' => Certificate::class,
        '/certificates/{id}/file' => Certificate::class,
        '/me/certificates/{id}/file' => Certificate::class,
        // FBK-1 · FBK-2 · Reunión 1:1 y compromiso de A: B no los ve ni los toca.
        'OneOnOne' => OneOnOneMeeting::class,
        '/one-on-one-items/{id}/complete' => OneOnOneItem::class,
        '/one-on-one-items/{id}/drop' => OneOnOneItem::class,
        // FBK-3 · Declinar una solicitud de feedback de A.
        '/feedback-requests/{id}/decline' => FeedbackRequest::class,
        // ONB-6 · Evaluación del periodo de prueba de A: B no la ve ni la envía, decide o cancela.
        '/probation-reviews/{id}' => ProbationReview::class,
        '/probation-reviews/{id}/submit' => ProbationReview::class,
        '/probation-reviews/{id}/decide' => ProbationReview::class,
        '/probation-reviews/{id}/cancel' => ProbationReview::class,
        // La búsqueda global se prueba sembrando usuarios de A: B no debe encontrarlos.
        '/search' => User::class,
        // TSH-4 · El costeo se arma con las hojas de tiempo: se siembra una hoja de A y B no debe ver nada.
        'ProjectCost' => Timesheet::class,
        // OFF-4 · El portal del ex colaborador busca el documento solo entre los propios: el de A no aparece para B.
        '/me/former-employee-documents/{id}/file' => OffboardingProcess::class,
        // ATS-8 · Postular a una vacante interna de A desde B: la vacante no existe para B.
        '/me/internal-jobs/{requisition_id}/apply' => JobRequisition::class,
        // CAR-1 · CAR-3 · Brechas de un colaborador de A y acciones propias del portal: B no las encuentra.
        '/employments/{employment_id}/development-gaps' => Employment::class,
        '/employments/{employment_id}/career-gaps' => Employment::class,
        '/me/development-plans/{id}/agree' => DevelopmentPlan::class,
        '/me/development-plan-actions/{id}/progress' => DevelopmentPlanAction::class,
        // CAR-6 · Cuestionario de potencial (rutas EXTRA sin recurso propio).
        '/potential-questionnaires/{id}' => PotentialQuestionnaire::class,
        '/potential-questionnaires/{id}/archive' => PotentialQuestionnaire::class,
        // Listados propios o de registro (sin esquema de recurso): se siembran avisos y entregas de A.
        '/notifications' => Notification::class,
        '/trash/{id}/restore' => User::class,
        '/me/sessions/{id}/revoke' => User::class,
        // NOT-4: quitar un dispositivo push de A.
        '/push-devices/{id}/revoke' => PushDevice::class,
        'CustomField' => CustomFieldDefinition::class,
        '/settings/{group}' => TenantSetting::class,
        '/notification-deliveries' => NotificationDelivery::class,
        // PER-11 · El resumen del ejercicio se pide por la relación de un movimiento del libro de A.
        '/employments/{employment_id}/fifth-category-summary' => FifthCategoryLedgerEntry::class,
        // NOT-3: reactivar la dirección que rebotó en una entrega de A.
        '/notification-deliveries/{id}/clear-bounce' => NotificationDelivery::class,
        // WFL-5 · Las reglas y su centro de ejecuciones usan el contrato Workflow / WorkflowRun.
        'Workflow' => AutomationRule::class,
        'WorkflowRun' => AutomationRun::class,
        // CFG-10: catálogos propios de A (por código) y sus elementos (por id).
        '/catalogs' => Catalog::class,
        '/catalogs/{code}/items' => Catalog::class,
        '/catalog-items/{id}' => CatalogItem::class,
        // IMP-3 · IMP-4: el avance de A (un paso propio) y el paquete que A instaló; B no los toca.
        '/setup-checklist/{code}/skip' => SetupChecklistItem::class,
        '/setup-checklist/{code}/reopen' => SetupChecklistItem::class,
        // OKR-1 · Ciclos de objetivos de A (se editan, abren y cierran por id).
        '/goal-cycles/{id}' => GoalCycle::class,
        '/goal-cycles/{id}/activate' => GoalCycle::class,
        '/goal-cycles/{id}/close' => GoalCycle::class,
        // CMP-3 · CMP-4 · Habilidades y niveles: B no ve ni toca las de una relación laboral de A.
        '/me/skills/{id}' => EmploymentSkill::class,
        '/employment-skills/{id}/validate' => EmploymentSkill::class,
        '/employment-skills/{id}/reject' => EmploymentSkill::class,
        '/employments/{employment_id}/skills' => EmploymentSkill::class,
        '/employments/{employment_id}/competency-levels' => EmploymentSkill::class,
        '/employments/{employment_id}/competency-gaps' => EmploymentSkill::class,
        '/setup/country-packs/{code}/apply' => TenantCountryPack::class,
        '/catalog-items/{id}/archive' => CatalogItem::class,
        '/catalog-items/{id}/reactivate' => CatalogItem::class,
        // VAC-2: el saldo de vacaciones se identifica por la relación laboral de A.
        'VacationBalance' => Employment::class,
        // VAC-5 · Líneas del rol anual de A y alertas de acumulación de sus relaciones.
        '/vacation-schedule-lines/{id}/confirm' => VacationScheduleLine::class,
        '/vacation-schedule-lines/{id}/decline' => VacationScheduleLine::class,
        '/vacation-schedule-lines/{id}/withdraw' => VacationScheduleLine::class,
        '/vacation-accumulation-alerts' => Employment::class,
        // AUS-1: historia de reglas de un tipo de ausencia de A.
        '/absence-types/{id}/rules' => AbsenceType::class,
        // AUS-2: ausencias de A (esquema Absence), su registro directo y sus sustentos.
        'Absence' => AbsenceRequest::class,
        '/absences/{id}/register' => AbsenceRequest::class,
        '/absences/{id}/attachments' => AbsenceRequest::class,
        '/absences/{id}/attachments/{attachment_id}' => AbsenceRequest::class,
        // AUS-3: certificado médico de una ausencia de A, acumulado de su relación y expedientes de subsidio de A.
        '/absences/{id}/medical-certificate' => AbsenceRequest::class,
        '/employments/{employment_id}/medical-leave-summary' => AbsenceRequest::class,
        // AUS-6: resumen de ausencias del periodo de una relación laboral de A.
        '/employments/{employment_id}/absence-summary' => AbsenceRequest::class,
        '/absence-subsidies/{id}' => AbsenceSubsidyCase::class,
        '/absence-subsidies/{id}/file' => AbsenceSubsidyCase::class,
        '/absence-subsidies/{id}/observe' => AbsenceSubsidyCase::class,
        '/absence-subsidies/{id}/approve' => AbsenceSubsidyCase::class,
        '/absence-subsidies/{id}/reject' => AbsenceSubsidyCase::class,
        '/absence-subsidies/{id}/reimburse' => AbsenceSubsidyCase::class,
        '/absence-subsidies' => AbsenceSubsidyCase::class,
        // ORG-4: distribución por centros de costo de una relación laboral de A.
        '/employments/{employment_id}/cost-distributions' => EmploymentCostDistribution::class,
        // ORG-3: historia e impacto de una unidad de A; niveles de unidad de A.
        '/org-units/{id}/history' => OrgUnit::class,
        '/org-units/{id}/impact' => OrgUnit::class,
        '/org-unit-types/{id}' => OrgUnitType::class,
        // ORG-1 / ORG-5: historia del régimen de una empresa de A y versiones de un puesto de A.
        '/legal-entities/{id}/regimes' => LegalEntity::class,
        '/job-profiles/{id}/versions' => JobProfile::class,
        // ORG-6 / ORG-7: directorio, tarjeta y organigrama por personas con una relación laboral de A.
        '/directory' => DirectoryEmployment::class,
        '/directory/{employment_id}' => DirectoryEmployment::class,
        '/org-chart' => DirectoryEmployment::class,
        // COL-6: derechohabientes de la persona de una relación laboral de A (baja y sustento).
        '/employments/{employment_id}/dependents' => Dependent::class,
        '/employments/{employment_id}/dependents/{id}' => Dependent::class,
        '/employments/{employment_id}/dependents/{id}/deregister' => Dependent::class,
        '/employments/{employment_id}/dependents/{id}/proof' => Dependent::class,
        // COL-7: previsión, salud, coberturas y declaraciones de Vida Ley de una relación de A; pólizas y entidades de A.
        '/employments/{employment_id}/pension-affiliations' => PensionAffiliation::class,
        '/employments/{employment_id}/health-regimes' => HealthRegime::class,
        // NOM-2 · El régimen de la relación vive en employment_labor_regimes (el mismo modelo de COL-7).
        '/employments/{employment_id}/payroll-regime' => HealthRegime::class,
        // NOM-7 · El recálculo retroactivo es de una relación de A.
        '/employments/{employment_id}/payroll-retroactive' => HealthRegime::class,
        // NOM-6 · NOM-8 · Corridas de A, su resultado por relación y sus líneas.
        '/payroll-runs/{id}' => PayrollRun::class,
        '/payroll-runs/{id}/resume' => PayrollRun::class,
        '/payroll-runs/{id}/discard' => PayrollRun::class,
        '/payroll-runs/{id}/employments' => PayrollRun::class,
        '/payroll-run-employments/{id}/lines' => PayrollRunEmployment::class,
        '/payroll-run-lines/{id}/explanation' => PayrollRunLine::class,
        // PER-7 · PER-10 · Anomalías, umbrales y lotes de pago de A.
        '/payroll-run-anomalies/{id}/review' => PayrollRunAnomaly::class,
        '/payroll-run-anomalies/{id}/dismiss' => PayrollRunAnomaly::class,
        '/payroll-variance-thresholds/{id}' => PayrollVarianceThreshold::class,
        // PER-13 · Comparaciones de la planilla en paralelo y sus diferencias (otra tabla de A: 404 igual).
        '/payroll-parallel-comparisons/{id}' => PayrollRun::class,
        '/payroll-parallel-comparisons/{id}/download' => PayrollRun::class,
        '/payroll-parallel-comparisons/{id}/mark-ready' => PayrollRun::class,
        '/payroll-parallel-comparisons/{id}/reopen' => PayrollRun::class,
        '/payroll-parallel-differences/{id}/explain' => PayrollRun::class,
        // CUM-9 · El código de obligación no es un recurso de A: una ruta con código ajeno responde 404.
        '/payroll-obligations/{code}/responsible' => Catalog::class,
        // DEC-2 a DEC-6 · Declaraciones, plantillas bancarias y certificados de quinta de A.
        'DeclarationFile' => StatutoryFiling::class,
        '/declaration-files/{id}/accept' => StatutoryFiling::class,
        '/declaration-files/{id}/observe' => StatutoryFiling::class,
        '/declaration-files/{id}/files' => StatutoryFiling::class,
        '/declaration-files/{id}/files/{file_id}/file' => StatutoryFiling::class,
        '/bank-file-templates/{id}' => BankFileTemplate::class,
        '/withholding-certificates/{id}/certificate' => WithholdingCertificate::class,
        // DEC-8 · La ficha del registro laboral y su validación cuelgan de la relación laboral de A (sus códigos dependen
        // de las tablas paramétricas, que la prueba de aislamiento no siembra).
        '/employments/{employment_id}/registry-profiles' => Employment::class,
        '/employments/{employment_id}/registry-profiles/{id}' => Employment::class,
        '/employments/{employment_id}/registry-profiles/{id}/validate' => Employment::class,
        '/employments/{employment_id}/registry-validation' => Employment::class,
        '/payroll-payment-batches/{id}' => PayrollPaymentBatch::class,
        '/payroll-payment-batches/{id}/generate' => PayrollPaymentBatch::class,
        '/payroll-payment-batches/{id}/file' => PayrollPaymentBatch::class,
        '/payroll-payment-batches/{id}/confirm' => PayrollPaymentBatch::class,
        '/payroll-payment-batches/{id}/cancel' => PayrollPaymentBatch::class,
        // INT-3 · Envío por la conexión directa del banco.
        '/payroll-payment-batches/{id}/request-transmission' => PayrollPaymentBatch::class,
        '/payroll-payment-batches/{id}/approve-transmission' => PayrollPaymentBatch::class,
        '/payroll-payment-batches/{id}/fetch-results' => PayrollPaymentBatch::class,
        // INT-1 · INT-4 · INT-5 · INT-6 · Integraciones, conexiones SSO y calendario propio.
        'IntegrationConnection' => Integration::class,
        '/integrations/{id}/sync-runs' => Integration::class,
        '/integrations/{id}/devices' => Integration::class,
        '/auth/sso/{connection_id}/callback' => SsoConnection::class,
        '/me/calendar-links/{id}/revoke' => CalendarLink::class,
        // LOC-1 a LOC-3 · Contratos de servicios, constancias de suspensión y lotes de pago de locadores (mismos lotes).
        '/contractor-engagements/{id}' => ContractorEngagement::class,
        '/contractor-engagements/{id}/activate' => ContractorEngagement::class,
        '/contractor-engagements/{id}/end' => ContractorEngagement::class,
        '/contractor-engagements/{id}/cancel' => ContractorEngagement::class,
        '/contractor-engagements/{id}/renew' => ContractorEngagement::class,
        '/contractor-withholding-suspensions/{id}/revoke' => ContractorWithholdingSuspension::class,
        '/contractor-payment-batches/{id}' => PayrollPaymentBatch::class,
        '/contractor-payment-batches/{id}/generate' => PayrollPaymentBatch::class,
        '/contractor-payment-batches/{id}/file' => PayrollPaymentBatch::class,
        '/contractor-payment-batches/{id}/confirm' => PayrollPaymentBatch::class,
        '/contractor-payment-batches/{id}/cancel' => PayrollPaymentBatch::class,
        '/cts-deposits/{id}/deposit' => CtsDeposit::class,
        '/profit-sharing-distributions/{id}' => ProfitSharingDistribution::class,
        '/profit-sharing-distributions/{id}/calculate' => ProfitSharingDistribution::class,
        '/profit-sharing-distributions/{id}/approve' => ProfitSharingDistribution::class,
        // CPT-4 · Editar una cuenta contable de A.
        '/accounting-accounts/{id}' => AccountingAccount::class,
        '/employments/{employment_id}/insurance-coverages' => InsuranceCoverage::class,
        '/employments/{employment_id}/insurance-coverages/{id}/end' => InsuranceCoverage::class,
        '/employments/{employment_id}/life-insurance-declarations' => LifeInsuranceBeneficiary::class,
        '/employments/{employment_id}/life-insurance-declarations/{id}/file' => LifeInsuranceBeneficiary::class,
        '/insurance-policies' => InsurancePolicy::class,
        '/insurance-policies/{id}' => InsurancePolicy::class,
        '/health-providers' => HealthProvider::class,
        // COL-8: cuentas de pago de una relación de A y sus acciones.
        // HIS-3 · Compensación con vigencia y cambios de sueldo de una relación de A.
        '/employments/{employment_id}/compensations' => Compensation::class,
        '/employments/{employment_id}/compensations/{id}' => Compensation::class,
        '/employments/{employment_id}/compensation-changes' => CompensationChange::class,
        '/employments/{employment_id}/compensation-changes/{id}' => CompensationChange::class,
        '/employments/{employment_id}/compensation-changes/{id}/cancel' => CompensationChange::class,
        // COM-1 · COM-3: compensación total y posición en banda de una relación de A.
        '/employments/{employment_id}/band-position' => Compensation::class,
        '/employments/{employment_id}/total-compensation' => Compensation::class,
        // COM-7 · COM-8: política, acuse, reporte de brecha y sus líneas de A.
        '/salary-policies/{id}' => SalaryPolicy::class,
        '/salary-policies/{id}/publish' => SalaryPolicy::class,
        '/me/salary-policy-communications/{id}/acknowledge' => SalaryPolicyCommunication::class,
        // ANA-4 · RPT-2 · Vistas guardadas y ejecuciones de reportes (rutas sin GET del recurso).
        '/analytics/views/{id}' => AnalyticsSavedView::class,
        '/whatsapp/contacts/{id}/revoke' => WhatsAppContact::class,
        '/whatsapp/conversations/{id}/close' => WhatsAppConversation::class,
        '/report-runs/{id}' => ReportRun::class,
        '/pay-equity-reports/{id}' => PayEquityReport::class,
        '/pay-equity-reports/{id}/finalize' => PayEquityReport::class,
        '/pay-equity-report-lines/{id}' => PayEquityReportLine::class,
        '/employments/{employment_id}/bank-accounts' => BankAccount::class,
        '/employments/{employment_id}/bank-accounts/{id}/approve' => BankAccount::class,
        '/employments/{employment_id}/bank-accounts/{id}/reject' => BankAccount::class,
        '/employments/{employment_id}/bank-accounts/{id}/cancel' => BankAccount::class,
        // POS-1 / POS-2: acciones e historias de una posición de A.
        // POS-3 · POS-4: solicitudes de posición y presupuestos de dotación de A.
        '/position-requests/{id}' => PositionRequest::class,
        '/position-requests/{id}/submit' => PositionRequest::class,
        '/position-requests/{id}/cancel' => PositionRequest::class,
        '/headcount-budgets/{id}' => HeadcountBudget::class,
        // POS-5 · Línea de un escenario de A (la ruta no tiene GET propio).
        '/headcount-scenario-lines/{id}' => HeadcountPlanLine::class,
        '/positions/{id}/reject' => Position::class,
        '/positions/{id}/open-recruitment' => Position::class,
        '/positions/{id}/cancel-recruitment' => Position::class,
        '/positions/{id}/occupants' => Position::class,
        '/positions/{id}/status-events' => Position::class,
        '/positions/{id}/reporting-line' => Position::class,
        // CON-2 · CON-3: acciones, documento y cadena de contratos de una relación de A; acciones de sus adendas.
        '/contracts/{id}/submit' => Contract::class,
        '/contracts/{id}/approve' => Contract::class,
        '/contracts/{id}/return' => Contract::class,
        '/contracts/{id}/register-signature' => Contract::class,
        '/contracts/{id}/decline-signature' => Contract::class,
        '/contracts/{id}/void' => Contract::class,
        '/contracts/{id}/terminate' => Contract::class,
        '/contracts/{id}/renew' => Contract::class,
        '/contracts/{id}/document' => Contract::class,
        '/employments/{employment_id}/contracts' => Contract::class,
        '/contract-addenda/{id}/issue' => ContractAddendum::class,
        '/contract-addenda/{id}/register-signature' => ContractAddendum::class,
        '/contract-addenda/{id}/cancel' => ContractAddendum::class,
        '/contract-addenda/{id}/document' => ContractAddendum::class,
        // DOC-1 · DOC-2 · Tipos documentales y documentos por vencer (respuesta genérica).
        '/document-categories/{id}' => DocumentCategory::class,
        // ESS-4 · ESS-5: constancias, solicitudes a RRHH y sus tipos de A.
        '/certificate-requests/{id}' => CertificateRequest::class,
        '/certificate-requests/{id}/file' => CertificateRequest::class,
        '/certificate-requests/{id}/issue' => CertificateRequest::class,
        '/certificate-requests/{id}/reject' => CertificateRequest::class,
        '/ticket-categories/{id}' => TicketCategory::class,
        // SAS-8 · Autorizaciones al soporte de la organización A: B no las revoca.
        '/support-access/grants/{id}/revoke' => SupportAccessGrant::class,
        // EST-1 · EST-2: B no revoca la delegación de A ni ve ni entra a A como cliente de su estudio.
        '/partner-access/{id}/revoke' => PartnerAccessGrant::class,
        '/partner/clients/{id}' => PartnerAccessGrant::class,
        '/partner/clients/{id}/enter' => PartnerAccessGrant::class,
        'Ticket' => Ticket::class,
        // AYU-5 · Valorar un artículo propio de otra organización: 404 (la ayuda del producto es compartida).
        '/help/articles/{id}/feedback' => HelpOrgArticle::class,
        '/tickets/{id}/messages' => Ticket::class,
        '/tickets/{id}/messages/{message_id}/file' => Ticket::class,
        // HSD-3 · HSD-4 · HSD-5 · HSD-7: colas, políticas de SLA, respuestas y categorías de A; mover, enlazar y valorar solicitudes de A.
        '/ticket-queues/{id}' => TicketQueue::class,
        '/sla-policies/{id}' => SlaPolicy::class,
        '/ticket-response-templates/{id}' => TicketResponseTemplate::class,
        '/kb-categories/{id}' => KbCategory::class,
        '/tickets/{id}/move' => Ticket::class,
        '/tickets/{id}/rate' => Ticket::class,
        '/tickets/{id}/articles' => Ticket::class,
        '/document-categories/{id}/archive' => DocumentCategory::class,
        '/document-categories/{id}/restore' => DocumentCategory::class,
        '/documents/expiring' => Document::class,
        '/employments/{employment_id}/documents' => Document::class,
        '/employments/{employment_id}/linked-documents/{ref}/file' => Document::class,
        // DOC-3 · DOC-4 · DOC-5: entregar y cancelar una solicitud de A; vista previa y generación con una plantilla de A.
        // DOC-6 · CON-5: el firmante (portal) y los lotes de renovación de A.
        '/me/signature-requests/{id}' => SignatureRequest::class,
        '/me/signature-requests/{id}/code' => SignatureRequest::class,
        '/me/signature-requests/{id}/decline' => SignatureRequest::class,
        '/me/signature-requests/{id}/document' => SignatureRequest::class,
        '/me/signature-requests/{id}/sign' => SignatureRequest::class,
        '/me/signature-requests/{id}/view' => SignatureRequest::class,
        '/contract-renewal-batches/{id}' => ContractRenewalBatch::class,
        '/contract-renewal-batches/{id}/cancel' => ContractRenewalBatch::class,
        '/contract-renewal-batches/{id}/send' => ContractRenewalBatch::class,
        '/document-requests/{id}/submit' => DocumentRequest::class,
        '/document-requests/{id}/cancel' => DocumentRequest::class,
        '/document-templates/{id}/preview' => DocumentTemplate::class,
        '/document-templates/{id}/generate' => DocumentTemplate::class,
        // COL-5: historia y movimientos de la asignación de una relación laboral de A.
        '/employments/{employment_id}/assignments' => Employment::class,
        // TUR-1 · TUR-2: horario con vigencia, política aplicable y días esperados de una relación de A.
        '/employments/{employment_id}/work-schedules' => Employment::class,
        '/employments/{employment_id}/time-policy' => Employment::class,
        '/employments/{employment_id}/expected-days' => Employment::class,
        '/employments/{employment_id}/assignments/{id}' => Employment::class,
        // HIS-2 · HIS-4: movimientos de personal de una relación de A (programados, en aprobación) y sus acciones.
        '/employments/{employment_id}/personnel-actions' => PersonnelAction::class,
        '/employments/{employment_id}/personnel-actions/propose' => PersonnelAction::class,
        '/personnel-actions' => PersonnelAction::class,
        '/personnel-actions/{id}' => PersonnelAction::class,
        '/personnel-actions/{id}/cancel' => PersonnelAction::class,
        '/personnel-actions/{id}/correct' => PersonnelAction::class,
        // BOL-2 · BOL-5: la boleta propia (portal) de A y sus acciones.
        '/me/payslips/{id}' => Payslip::class,
        '/me/payslips/{id}/file' => Payslip::class,
        '/me/payslips/{id}/acknowledge' => Payslip::class,
        '/me/payslips/{id}/explanation' => Payslip::class,
        // LIQ-1 a LIQ-4 · Liquidaciones de beneficios sociales de A.
        'Settlement' => Settlement::class,
        '/settlements/{id}' => Settlement::class,
        '/settlements/{id}/calculate' => Settlement::class,
        '/settlements/{id}/submit' => Settlement::class,
        '/settlements/{id}/approve' => Settlement::class,
        '/settlements/{id}/return' => Settlement::class,
        '/settlements/{id}/mark-paid' => Settlement::class,
        '/settlements/{id}/documents' => Settlement::class,
        '/settlements/{id}/deliver-documents' => Settlement::class,
        '/settlements/{id}/void' => Settlement::class,
        // PRV-3 · Formato y archivo de exportación contable de A; PRE-2 · saldo de una relación de A.
        '/accounting-export-templates/{id}' => AccountingExportTemplate::class,
        '/accounting-exports/{id}/download' => AccountingExport::class,
        '/employments/{employment_id}/advance-balance' => SalaryAdvance::class,
        // IAR-2 · IAR-11: la bitácora de IA de A y la valoración de una respuesta de A.
        // ASI-1 · ASI-2 · ASI-4 · ASI-7 · Marcas, dispositivos, redes y bandeja de A; las rutas del dispositivo (kiosko y
        // reloj) buscan el dispositivo en la organización del host: uno de A responde 404 desde B.
        'TimePunch' => AttendancePunch::class,
        'PunchDevice' => AttendanceDevice::class,
        'AttendanceNetwork' => AttendanceAllowedNetwork::class,
        // ASI-3 · Geocercas de A.
        'Geofence' => AttendanceGeofence::class,
        '/attendance-unmatched-punches' => AttendanceUnmatchedPunch::class,
        '/attendance-unmatched-punches/{id}/resolve' => AttendanceUnmatchedPunch::class,
        '/attendance-unmatched-punches/{id}/discard' => AttendanceUnmatchedPunch::class,
        // ONB-1 · Portal de pre-ingreso: el enlace de un expediente de A no existe desde el host de B.
        '/preboarding/{token}' => PreboardingSubmission::class,
        '/preboarding/{token}/verification-code' => PreboardingSubmission::class,
        '/preboarding/{token}/session' => PreboardingSubmission::class,
        '/preboarding/{token}/form' => PreboardingSubmission::class,
        '/preboarding/{token}/documents/{code}' => PreboardingSubmission::class,
        '/preboarding/{token}/submit' => PreboardingSubmission::class,
        '/kiosk/{device_id}' => AttendanceDevice::class,
        '/kiosk/{device_id}/punches' => AttendanceDevice::class,
        '/integrations/biometric/{device_id}/punches' => AttendanceDevice::class,
        // ASI-8 · ASI-9 · Regularizaciones de A y la asistencia de un periodo de planilla de A.
        '/attendance-corrections/{id}' => AttendanceCorrectionRequest::class,
        '/attendance-corrections/{id}/approve' => AttendanceCorrectionRequest::class,
        '/attendance-corrections/{id}/reject' => AttendanceCorrectionRequest::class,
        '/attendance-corrections/{id}/cancel' => AttendanceCorrectionRequest::class,
        '/attendance-periods/{period}' => PayrollPeriod::class,
        '/attendance-periods/{period}/close' => PayrollPeriod::class,
        '/attendance-periods/{period}/reopen' => PayrollPeriod::class,
        'AiUsageLog' => AiInteraction::class,
        '/ai/help-assistant/answers/{id}/feedback' => AiInteraction::class,
        // IAR-4 · IAR-5 · Borradores propios y resúmenes sobre un candidato o una encuesta de la organización.
        '/ai/drafts/{id}' => AiSuggestion::class,
        '/ai/drafts/{id}/accept' => AiSuggestion::class,
        '/ai/drafts/{id}/discard' => AiSuggestion::class,
        '/ai/drafts/{id}/regenerate' => AiSuggestion::class,
        '/ai/summaries/candidates/{candidate_id}' => Candidate::class,
        '/ai/summaries/surveys/{survey_id}/comments' => Survey::class,
        '/ai/summaries/payroll-periods/{period_id}' => PayrollPeriod::class,
        // DES-5 · Sesiones de calibración (rutas propias, sin esquema de recurso).
        '/calibration-sessions/{id}' => CalibrationSession::class,
        '/calibration-sessions/{id}/adjustments' => CalibrationSession::class,
        '/calibration-sessions/{id}/close' => CalibrationSession::class,
        // CIN-1 · RN-CIN-05 · Publicación del jefe a su equipo (ruta propia sobre posts).
        '/team-announcements/{id}' => Announcement::class,
        // DES-6 · Pestaña de desempeño de la ficha.
        '/employments/{employment_id}/performance-results' => Employment::class,
        // DEN-1 · DIS-1 · DIS-2 · Canales, tipos de falta y descargos propios (rutas propias sin GET del ítem).
        '/complaint-channels/{id}' => ComplaintChannel::class,
        '/complaint-channels/{id}/complaints' => ComplaintChannel::class,
        '/disciplinary-fault-types/{id}' => DisciplinaryFaultType::class,
        '/me/disciplinary-cases/{id}/defense' => DisciplinaryCase::class,
        '/employments/{employment_id}/disciplinary-history' => Employment::class,
        // ACT · GAS · Rutas propias de activos, EPP y gastos (sin esquema de recurso).
        '/assets/{id}/release' => Asset::class,
        '/assets/{id}/recover' => Asset::class,
        '/assets/{id}/history' => Asset::class,
        '/employments/{employment_id}/assets' => Employment::class,
        '/employments/{employment_id}/sizes' => Employment::class,
        '/me/asset-assignments/{id}/sign' => AssetAssignment::class,
        '/ppe-items/{id}' => PpeItem::class,
        '/ppe-requirements/{id}' => PpeRequirement::class,
        '/expense-categories/{id}' => ExpenseCategory::class,
        '/expense-categories/{id}/archive' => ExpenseCategory::class,
        '/expense-categories/{id}/restore' => ExpenseCategory::class,
        '/expense-reports/{id}/items' => ExpenseReport::class,
        '/expense-reports/{id}/items/{item_id}' => ExpenseReport::class,
        '/expense-reports/{id}/items/{item_id}/receipt' => ExpenseReport::class,
        '/expense-reports/{id}/observe' => ExpenseReport::class,
        '/expense-reports/{id}/finance-approve' => ExpenseReport::class,
        '/expense-reports/{id}/cancel' => ExpenseReport::class,
        '/travel-advances/{id}/deliver' => TravelAdvance::class,
        '/travel-advances/{id}/authorize-deduction' => TravelAdvance::class,
        '/travel-advances/{id}/close' => TravelAdvance::class,
        '/expense-payment-batches/{id}' => PayrollPaymentBatch::class,
        '/expense-payment-batches/{id}/generate' => PayrollPaymentBatch::class,
        '/expense-payment-batches/{id}/file' => PayrollPaymentBatch::class,
        '/expense-payment-batches/{id}/confirm' => PayrollPaymentBatch::class,
        '/expense-payment-batches/{id}/cancel' => PayrollPaymentBatch::class,
    ];

    /**
     * Listados sin esquema de recurso propio que igual devuelven datos de la
     * organización: exigen un modelo declarado en MODEL_OVERRIDES con su ruta.
     *
     * @var array<int, string>
     */
    public const AGGREGATING_COLLECTIONS = ['/search', '/notifications', '/notification-deliveries', '/catalogs', '/directory', '/org-chart', '/insurance-policies', '/health-providers', '/personnel-actions', '/absence-subsidies', '/documents/expiring', '/attendance-unmatched-punches'];

    /**
     * AYU-2 · AYU-3: la ayuda del producto es contenido de la plataforma, el mismo para todas las
     * organizaciones (help_articles no tiene tenant_id). Lo que cambia por organización es qué artículos se
     * ven (módulos contratados, roles y pantallas, RN-AYU-01), y eso se prueba en HelpCenterTest.
     * NOM-2: los regímenes laborales son catálogo del país (labor_regimes sin tenant_id) con la estrategia
     * del paquete; el régimen de cada relación sí se aísla (/employments/{employment_id}/payroll-regime).
     * PAR-1 · PAR-6: los parámetros legales y las tablas salariales son catálogo del país (legal_parameters sin
     * tenant_id); lo propio de la organización (valores propios, confirmaciones y verificaciones) tiene RLS y su
     * aislamiento se prueba en LegalParametersTest.
     *
     * @var array<int, string>
     */
    public const SHARED_PRODUCT_CONTENT = ['/statutory-file-layouts', '/statutory-file-layouts/{id}', '/help/articles/{id}', '/help/screens/{screen_key}', '/help/tours/{tour_key}/complete', '/payroll-regimes', '/payroll-regimes/{id}', '/payroll-regimes/{id}/parameters',
        '/legal-parameters/{id}', '/legal-parameters/{id}/add-value', '/legal-parameters/{id}/confirm', '/wage-tables/{id}', '/wage-tables/{id}/verify',
        // PAI-1 · Los paquetes de país son del producto; activar uno solo toca empresas de la organización activa (probado en tests/Feature/Imports/CountryPackContractTest).
        '/country-packs/{code}', '/country-packs/{code}/activate'];

    /** @var array<int, string> Permisos de operaciones que no requieren aislamiento por id */
    private const EXEMPT_PERMISSIONS = ['public', 'platform'];

    /** @var array<string, User> */
    private array $actors = [];

    /** @var array<int, string> */
    private const HTTP_METHODS = ['get', 'post', 'put', 'patch', 'delete'];

    /**
     * @param  array<string, mixed>  $spec  OpenAPI ya parseado
     */
    public function __construct(private readonly array $spec) {}

    /**
     * Operaciones del contrato con ruta registrada en Laravel.
     *
     * @param  iterable<Route>  $routes
     * @return array<int, array{method: string, path: string, operation: array<string, mixed>}>
     */
    public function registeredOperations(iterable $routes): array
    {
        $registered = [];
        foreach ($routes as $route) {
            $uri = '/'.ltrim($route->uri(), '/');
            if (! str_starts_with($uri, '/api/v1/') || str_contains($uri, '/__')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                $registered[strtolower($method).' '.substr($uri, strlen('/api/v1'))] = true;
            }
        }

        $operations = [];
        /** @var array<string, array<string, mixed>> $paths */
        $paths = $this->spec['paths'] ?? [];
        foreach ($paths as $path => $item) {
            foreach (self::HTTP_METHODS as $method) {
                $key = $method.' '.$this->laravelPath($path);
                if (isset($item[$method]) && isset($registered[$key])) {
                    /** @var array<string, mixed> $op */
                    $op = $item[$method];
                    $operations[] = ['method' => $method, 'path' => $path, 'operation' => $op];
                }
            }
        }

        return $operations;
    }

    /**
     * Rutas registradas bajo /api/v1 que no están en el contrato.
     *
     * @param  iterable<Route>  $routes
     * @return array<int, string>
     */
    public function routesMissingFromContract(iterable $routes): array
    {
        $contract = [];
        /** @var array<string, array<string, mixed>> $paths */
        $paths = $this->spec['paths'] ?? [];
        foreach ($paths as $path => $item) {
            foreach (self::HTTP_METHODS as $method) {
                if (isset($item[$method])) {
                    $contract[$method.' '.$this->laravelPath($path)] = true;
                }
            }
        }

        $missing = [];
        foreach ($routes as $route) {
            $uri = '/'.ltrim($route->uri(), '/');
            if (! str_starts_with($uri, '/api/v1/') || str_contains($uri, '/__')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                $method = strtolower($method);
                if ($method === 'head' || $method === 'options') {
                    continue;
                }
                $key = $method.' '.substr($uri, strlen('/api/v1'));
                if (! isset($contract[$key])) {
                    $missing[] = strtoupper($method).' '.$uri;
                }
            }
        }

        return $missing;
    }

    /**
     * Ejecuta la batería cruzada. Devuelve infracciones y endpoints no cubiertos.
     *
     * @param  array<int, array{method: string, path: string, operation: array<string, mixed>}>  $operations
     * @return array{violations: array<int, string>, uncovered: array<int, string>, checked: int}
     */
    public function run(TestCase $test, array $operations, string $tenantA, string $tenantB): array
    {
        $violations = [];
        $uncovered = [];
        $checked = 0;

        foreach ($operations as $op) {
            $label = strtoupper($op['method']).' '.$op['path'];
            $permission = (string) ($op['operation']['x-permission'] ?? '');
            if (in_array($permission, self::EXEMPT_PERMISSIONS, true) && ! str_contains($op['path'], '{')) {
                continue;
            }
            // Consola SaaS (SAS-1): opera entre organizaciones por diseño y responde 404 desde el
            // host de una organización; su frontera se prueba en tests/Feature/Platform.
            if (str_starts_with($op['path'], '/platform/') && ($permission === 'public' || str_starts_with($permission, 'platform'))) {
                continue;
            }

            // Sitio comercial (WEB-5 a WEB-7): rutas públicas sin organización, identificadas por un token de un solo
            // uso o por un dato público (RUC, subdominio); su frontera se prueba en tests/Feature/Platform/SiteFormsTest.
            if (str_starts_with($op['path'], '/public/') && $permission === 'public') {
                continue;
            }

            if (in_array($op['path'], self::SHARED_PRODUCT_CONTENT, true)) {
                continue;
            }

            $schema = $this->resourceSchema($op['path'], $op['method']);
            $hasParam = str_contains($op['path'], '{');

            // Acciones sobre la propia sesión o el propio usuario (logout, preferencias):
            // no hay recurso de organización que sembrar.
            if (! $hasParam && $schema === null && ! in_array($op['path'], self::AGGREGATING_COLLECTIONS, true)) {
                continue;
            }

            $model = $this->modelFor($schema ?? $op['path']);
            if ($model === null) {
                $uncovered[] = $label.' (esquema '.($schema ?? '¿?').' sin modelo con HasFactory)';

                continue;
            }

            /** @var Model $record */
            $record = TenancyScope::runAs($tenantA, fn () => $model::factory()->create());
            $checked++;

            $response = $this->callAsTenant($test, $tenantB, $op['method'], $this->fillPath($op['path'], $record));

            if (str_contains($op['path'], '{')) {
                if ($response->status() !== 404) {
                    $violations[] = "{$label}: esperaba 404 con un recurso de otra organización, obtuvo {$response->status()}";
                }
            } elseif ($response->isSuccessful() && $this->bodyMentions($response, (string) $record->getKey())) {
                $violations[] = "{$label}: la respuesta de la organización B contiene un recurso de A";
            }

            // Búsqueda: el mismo listado con q= y el id de A no debe devolverlo.
            if ($op['method'] === 'get' && ! str_contains($op['path'], '{')) {
                // Se busca por el nombre visible del recurso (o su id si no tiene).
                $term = (string) ($record->getAttribute('display_name') ?? $record->getAttribute('name') ?? $record->getAttribute('legal_name') ?? $record->getKey());
                $search = $this->callAsTenant($test, $tenantB, 'get', $op['path'].'?q='.urlencode($term));
                if ($search->isSuccessful() && $this->bodyMentions($search, (string) $record->getKey())) {
                    $violations[] = "{$label}?q=: la búsqueda de B devuelve un recurso de A";
                }
            }
        }

        return ['violations' => $violations, 'uncovered' => $uncovered, 'checked' => $checked];
    }

    private function callAsTenant(TestCase $test, string $tenantId, string $method, string $path): TestResponse
    {
        TenancyScope::clear();

        // Usuario de B con todos los permisos y módulos: el único obstáculo debe ser el aislamiento.
        $this->actors[$tenantId] ??= IdentityFixtures::userWithPermissions($tenantId);
        $test->actingAs($this->actors[$tenantId], 'ayni');

        $response = $test->withHeaders([
            'X-Tenant-Id' => $tenantId,
            'Idempotency-Key' => (string) Str::uuid(),
        ])->json(strtoupper($method), '/api/v1'.$path, []);

        TenancyScope::clear();

        return $response;
    }

    /**
     * Esquema del recurso dueño de la ruta: el de la respuesta GET del prefijo
     * hasta el primer parámetro, o el del ítem del listado.
     */
    public function resourceSchema(string $path, string $method): ?string
    {
        /** @var array<string, array<string, mixed>> $paths */
        $paths = $this->spec['paths'] ?? [];

        if (preg_match('#^(.*?\{[a-z_]+\})#', $path, $m) === 1) {
            $resourcePath = $m[1];
            $get = $paths[$resourcePath]['get'] ?? null;

            return is_array($get) ? $this->schemaFromResponse($get) : null;
        }

        $op = $paths[$path]['get'] ?? $paths[$path][$method] ?? null;

        return is_array($op) ? $this->schemaFromResponse($op) : null;
    }

    /**
     * @param  array<string, mixed>  $operation
     */
    private function schemaFromResponse(array $operation): ?string
    {
        $json = json_encode($operation['responses']['200'] ?? $operation['responses']['201'] ?? []);
        if ($json !== false && preg_match_all('#"\#\\\\/components\\\\/schemas\\\\/([A-Za-z0-9]+)"#', $json, $m) > 0) {
            foreach ($m[1] as $name) {
                if (! in_array($name, ['PageMeta', 'GenericEnvelope', 'Error', 'CursorMeta'], true)) {
                    return $name;
                }
            }
        }

        return null;
    }

    /**
     * @return class-string<Model>|null
     */
    public function modelFor(string $schema): ?string
    {
        $overrides = self::MODEL_OVERRIDES;
        $candidates = isset($overrides[$schema]) ? [$overrides[$schema]] : [];
        foreach (glob(base_path('app/Modules/*'), GLOB_ONLYDIR) ?: [] as $dir) {
            $candidates[] = 'App\\Modules\\'.basename($dir).'\\Infrastructure\\Models\\'.$schema;
        }

        foreach ($candidates as $class) {
            if (class_exists($class) && is_subclass_of($class, Model::class)
                && in_array(HasFactory::class, class_uses_recursive($class), true)) {
                /** @var class-string<Model> $class */
                return $class;
            }
        }

        return null;
    }

    private function fillPath(string $path, Model $record): string
    {
        return (string) preg_replace_callback('#\{([a-z_]+)\}#', function (array $m) use ($record): string {
            $value = $record->getAttribute($m[1]);

            return (string) ($value ?? $record->getKey());
        }, $path);
    }

    private function laravelPath(string $openApiPath): string
    {
        return $openApiPath;
    }

    private function bodyMentions(TestResponse $response, string $needle): bool
    {
        return $needle !== '' && str_contains((string) $response->getContent(), $needle);
    }
}
