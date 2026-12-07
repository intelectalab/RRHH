<?php

namespace App\Modules\Recruiting;

use App\Modules\Recruiting\Infrastructure\Subscribers\SyncJobBoardPosting;
use App\Modules\Recruiting\Infrastructure\Workflow\JobRequisitionOutcome;
use App\Shared\Outbox\OutboxService;
use App\Shared\Workflow\ApprovalOutcomeRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo ATS · Reclutamiento, portal de empleos y base de talento (kit/docs/modulos/M-ATS.md). Módulo comercial
 * recruiting. ATS-1: vacantes ligadas a posiciones; ATS-2: aprobación (WFL-2) y publicación por canales, con bolsas
 * externas por adaptador; ATS-3: portal público de empleos con datos estructurados para buscadores.
 */
final class RecruitingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(JobRequisitionOutcome::class));
        $this->app->make(OutboxService::class)->subscribe($this->app->make(SyncJobBoardPosting::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
