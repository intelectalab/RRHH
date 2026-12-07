<?php

namespace App\Modules\Timesheets;

use Illuminate\Support\ServiceProvider;

/**
 * Módulo TSH · Hojas de tiempo por proyecto (kit/docs/modulos/M-TSH.md). Módulo comercial timesheets.
 * TSH-1: proyectos con tareas y miembros; solo los miembros vigentes de un proyecto activo le imputan tiempo
 * (RN-TSH-02). Las hojas de tiempo (TSH-2) consumen ProjectChargeability.
 */
final class TimesheetsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
    }
}
