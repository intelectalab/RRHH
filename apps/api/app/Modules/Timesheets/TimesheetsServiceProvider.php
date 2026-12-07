<?php

namespace App\Modules\Timesheets;

use App\Modules\Timesheets\Infrastructure\Exports\ProjectCostsExportSource;
use App\Modules\Timesheets\Infrastructure\Subscribers\LockTimesheetsOnPayrollClose;
use App\Modules\Timesheets\Infrastructure\Workflow\TimesheetOutcome;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Outbox\OutboxService;
use App\Shared\Workflow\ApprovalOutcomeRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo TSH · Hojas de tiempo por proyecto (kit/docs/modulos/M-TSH.md). Módulo comercial timesheets.
 * TSH-1: proyectos con tareas y miembros; solo los miembros vigentes de un proyecto activo le imputan tiempo
 * (RN-TSH-02). TSH-2: hoja semanal comparada con la asistencia (RN-TSH-01). TSH-3: aprobación por el jefe, RRHH o
 * el responsable del proyecto, o por el centro de aprobaciones; bloqueo al cerrar planilla. TSH-4: costeo.
 */
final class TimesheetsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // TSH-3 · WFL-4 · Decisiones del centro de aprobaciones sobre hojas de tiempo.
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(TimesheetOutcome::class));
        // RN-TSH-05 · El cierre de planilla bloquea las hojas aprobadas del periodo.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(LockTimesheetsOnPayrollClose::class));
        // TSH-4 · Costeo de proyectos exportable con el servicio común (UI-11).
        $this->app->make(ExportRegistry::class)->register($this->app->make(ProjectCostsExportSource::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
