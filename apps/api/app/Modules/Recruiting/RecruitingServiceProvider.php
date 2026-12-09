<?php

namespace App\Modules\Recruiting;

use App\Modules\Recruiting\Infrastructure\Console\AnonymizeExpiredCandidates;
use App\Modules\Recruiting\Infrastructure\Subscribers\SendCandidateMessages;
use App\Modules\Recruiting\Infrastructure\Subscribers\StageChangeEffects;
use App\Modules\Recruiting\Infrastructure\Subscribers\SyncJobBoardPosting;
use App\Modules\Recruiting\Infrastructure\Workflow\JobRequisitionOutcome;
use App\Shared\Outbox\OutboxService;
use App\Shared\Workflow\ApprovalOutcomeRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo ATS · Reclutamiento, portal de empleos y base de talento (kit/docs/modulos/M-ATS.md). Módulo comercial
 * recruiting. ATS-1: vacantes ligadas a posiciones; ATS-2: aprobación (WFL-2) y publicación por canales, con bolsas
 * externas por adaptador; ATS-3: portal público de empleos con datos estructurados para buscadores; ATS-4: postulación
 * pública con formulario configurable y consentimiento; ATS-5: tablero por etapas; ATS-6: ficha del candidato;
 * ATS-7: base de talento; ATS-8: vacantes internas y referidos; ATS-9: indicadores y costos.
 */
final class RecruitingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(JobRequisitionOutcome::class));
        $outbox = $this->app->make(OutboxService::class);
        $outbox->subscribe($this->app->make(SyncJobBoardPosting::class));
        $outbox->subscribe($this->app->make(SendCandidateMessages::class));
        $outbox->subscribe($this->app->make(StageChangeEffects::class));
        if ($this->app->runningInConsole()) {
            $this->commands([AnonymizeExpiredCandidates::class]);
            $this->app->booted(function (): void {
                // RN-ATS-04 · Candidatos con el plazo de conservación vencido.
                $this->app->make(Schedule::class)->command('recruiting:anonymize-expired')->dailyAt('03:20')->withoutOverlapping();
            });
        }
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
