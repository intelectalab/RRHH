<?php

namespace App\Modules\Scheduling;

use App\Modules\Scheduling\Application\ScheduleResolver;
use App\Modules\Scheduling\Infrastructure\Workflow\ShiftSwapOutcome;
use App\Shared\Time\ScheduledWork;
use App\Shared\Workflow\ApprovalOutcomeRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo TUR · Horarios y turnos (kit/docs/modulos/M-TUR.md). Módulo comercial attendance.
 * Publica por el contrato App\Shared\Time\ScheduledWork lo que se espera de un trabajador en una fecha (turno
 * publicado, horario con vigencia o el de su política) y la política de tiempo vigente: lo consume ASI-8.
 */
final class SchedulingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(ScheduledWork::class, ScheduleResolver::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        // TUR-6 · El motor de aprobaciones devuelve aquí la decisión sobre un intercambio de turnos.
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(ShiftSwapOutcome::class));
    }
}
