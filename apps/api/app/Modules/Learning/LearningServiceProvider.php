<?php

namespace App\Modules\Learning;

use App\Modules\Learning\Infrastructure\Console\SweepLearningDueDates;
use App\Modules\Learning\Infrastructure\Integrations\LearningSyncHandler;
use App\Modules\Learning\Infrastructure\SelfService\CoursesHomeCard;
use App\Modules\Learning\Infrastructure\Subscribers\LearningOnEmploymentChanges;
use App\Shared\Integrations\Sync\SyncHandlerRegistry;
use App\Shared\Outbox\OutboxService;
use App\Shared\SelfService\HomeCardRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo LMS · Aprendizaje y plan anual de capacitación (kit/docs/modulos/M-LMS.md). Módulo comercial learning.
 * LMS-1 a LMS-3: cursos con lecciones ordenadas, contenidos protegidos y evaluación. LMS-4: certificados con código de
 * verificación y vigencia en el legajo. LMS-5: asignación manual y por regla. LMS-6: seguimiento y portal. LMS-7 y
 * LMS-8: plan anual, sesiones presenciales o externas con asistencia y comparativo planificado frente a ejecutado.
 */
final class LearningServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // LMS-6 · Tarjeta «Mis cursos» en el inicio del colaborador.
        $this->app->make(HomeCardRegistry::class)->register($this->app->make(CoursesHomeCard::class));
        // LMS-5 · RN-LMS-04 y RN-LMS-07 · Ingresos, cambios de puesto y ceses.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(LearningOnEmploymentChanges::class));
        // INT-7 · Catálogo de cursos externo por el marco de integraciones.
        $this->app->make(SyncHandlerRegistry::class)->register($this->app->make(LearningSyncHandler::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SweepLearningDueDates::class]);
            $this->app->booted(function (): void {
                // RN-LMS-02 · RN-LMS-03 · Vencidos, recordatorios y certificados por vencer.
                $this->app->make(Schedule::class)->command('learning:sweep')->dailyAt('06:35')->withoutOverlapping();
            });
        }
    }
}
