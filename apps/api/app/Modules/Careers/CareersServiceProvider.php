<?php

namespace App\Modules\Careers;

use App\Modules\Careers\Infrastructure\Exports\SuccessionMatrixExportSource;
use App\Modules\Careers\Infrastructure\Subscribers\SuccessionReviewOnChanges;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Outbox\OutboxService;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de desarrollo, carrera y sucesión (módulo comercial careers, M-CAR): planes de desarrollo (CAR-1), rutas de
 * carrera y brechas (CAR-2, CAR-3), sucesión de posiciones críticas y su matriz (CAR-4, CAR-5), matriz 9-box (CAR-6)
 * y sesiones de revisión de talento (CAR-7). Todo es insumo de decisiones humanas (C-08, RN-CAR-01).
 */
final class CareersServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // RN-CAR-09 · Cese o cambio de posición del titular o de un sucesor: el plan queda «por revisar».
        $this->app->make(OutboxService::class)->subscribe($this->app->make(SuccessionReviewOnChanges::class));
        // CAR-5 · La matriz de sucesión se exporta para el comité de talento (UI-11).
        $this->app->make(ExportRegistry::class)->register($this->app->make(SuccessionMatrixExportSource::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
