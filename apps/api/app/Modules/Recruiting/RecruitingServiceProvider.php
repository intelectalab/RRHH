<?php

namespace App\Modules\Recruiting;

use App\Modules\Recruiting\Console\ExpireJobOffers;
use App\Modules\Recruiting\Infrastructure\Console\AnonymizeExpiredCandidates;
use App\Modules\Recruiting\Infrastructure\Integrations\AssessmentSyncHandler;
use App\Modules\Recruiting\Infrastructure\Integrations\SendExternalAssessment;
use App\Modules\Recruiting\Infrastructure\Retention\CandidateRetentionTarget;
use App\Modules\Recruiting\Infrastructure\Subscribers\CandidateConsentRevoked;
use App\Modules\Recruiting\Infrastructure\Subscribers\SendCandidateMessages;
use App\Modules\Recruiting\Infrastructure\Subscribers\SendRecruitingMessages;
use App\Modules\Recruiting\Infrastructure\Subscribers\StageChangeEffects;
use App\Modules\Recruiting\Infrastructure\Subscribers\SyncInterviewCalendar;
use App\Modules\Recruiting\Infrastructure\Subscribers\SyncJobBoardPosting;
use App\Modules\Recruiting\Infrastructure\Workflow\JobOfferOutcome;
use App\Modules\Recruiting\Infrastructure\Workflow\JobRequisitionOutcome;
use App\Shared\Integrations\Sync\SyncHandlerRegistry;
use App\Shared\Outbox\OutboxService;
use App\Shared\Privacy\RetentionRegistry;
use App\Shared\Workflow\ApprovalOutcomeRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo ATS · Reclutamiento, portal de empleos y base de talento (kit/docs/modulos/M-ATS.md). Módulo comercial
 * recruiting. ATS-1: vacantes ligadas a posiciones; ATS-2: aprobación (WFL-2) y publicación por canales, con bolsas
 * externas por adaptador; ATS-3: portal público de empleos con datos estructurados para buscadores; ATS-4: postulación
 * pública con formulario configurable y consentimiento; ATS-5: tablero por etapas; ATS-6: ficha del candidato;
 * ATS-7: base de talento; ATS-8: vacantes internas y referidos; ATS-9: indicadores y costos.
 * ENT · Entrevistas y ofertas (kit/docs/modulos/M-ENT.md): agenda con calendario por adaptador (ENT-1), guías y
 * formularios (ENT-2), evaluación (ENT-3), oferta desde plantilla con su flujo (ENT-4, ENT-5) y contratación (ENT-6).
 */
final class RecruitingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // INT-7 · Evaluaciones externas por el marco de integraciones.
        $this->app->make(SyncHandlerRegistry::class)->register($this->app->make(AssessmentSyncHandler::class));
        $this->app->make(OutboxService::class)->subscribe($this->app->make(SendExternalAssessment::class));
        $registry = $this->app->make(ApprovalOutcomeRegistry::class);
        $registry->register($this->app->make(JobRequisitionOutcome::class));
        $registry->register($this->app->make(JobOfferOutcome::class));
        $outbox = $this->app->make(OutboxService::class);
        $outbox->subscribe($this->app->make(SyncJobBoardPosting::class));
        $outbox->subscribe($this->app->make(SendCandidateMessages::class));
        $outbox->subscribe($this->app->make(StageChangeEffects::class));
        $outbox->subscribe($this->app->make(SendRecruitingMessages::class));
        $outbox->subscribe($this->app->make(SyncInterviewCalendar::class));
        $outbox->subscribe($this->app->make(CandidateConsentRevoked::class));
        $this->app->make(RetentionRegistry::class)->register($this->app->make(CandidateRetentionTarget::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->loadRoutesFrom(__DIR__.'/Http/interview_routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([AnonymizeExpiredCandidates::class, ExpireJobOffers::class]);
            $this->app->booted(function (): void {
                // RN-ATS-04 · Candidatos con el plazo de conservación vencido.
                $this->app->make(Schedule::class)->command('recruiting:anonymize-expired')->dailyAt('03:20')->withoutOverlapping();
                // ENT-5 · RN-ENT-05 · Ofertas sin respuesta dentro del plazo.
                $this->app->make(Schedule::class)->command('offers:expire')->hourlyAt(7)->withoutOverlapping();
            });
        }
    }
}
