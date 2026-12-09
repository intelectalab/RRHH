<?php

namespace App\Modules\Compensation;

use App\Modules\Compensation\Infrastructure\Exports\CategoryChartExportSource;
use App\Modules\Compensation\Infrastructure\Subscribers\CommunicateSalaryPolicy;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Outbox\OutboxService;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo COM · Compensaciones, bandas, revisión salarial e igualdad salarial (kit/docs/modulos/M-COM.md). Módulo
 * comercial compensation. COM-1: compensación total leída de la fuente única. COM-2 y COM-3: bandas con versiones y
 * posición en banda. COM-4 a COM-6: campañas de revisión con presupuesto y cuatro niveles; los aumentos aprobados se
 * registran como compensación con vigencia. COM-7 y COM-8: cuadro de categorías, política salarial con acuse y brecha.
 */
final class CompensationServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // RN-COM-08 · Comunicación de la política salarial al ingreso, cambio de puesto o de remuneración.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(CommunicateSalaryPolicy::class));
        // COM-7 · Cuadro de categorías exportable para inspección (UI-11).
        $this->app->make(ExportRegistry::class)->register($this->app->make(CategoryChartExportSource::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
