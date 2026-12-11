<?php

namespace App\Modules\Sst;

use App\Modules\Sst\Console\SstSweep;
use App\Modules\Sst\Infrastructure\Subscribers\TrainingAttendanceOnCourseCompleted;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de seguridad y salud en el trabajo (módulo comercial sst, M-SST; Ley 29783 y DS 005-2012-TR): incidentes
 * (SST-1), IPERC (SST-2), inspecciones (SST-3), medidas correctivas (SST-4), exámenes médicos (SST-5), capacitaciones y
 * plan anual (SST-6), comité o supervisor (SST-7), registros obligatorios (SST-8), tablero (SST-9), proceso electoral
 * (SST-10) y sesiones con libro de actas (SST-11).
 */
final class SstServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // SST-6 · La asistencia a capacitaciones apoyadas en un curso llega por el evento del módulo de aprendizaje.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(TrainingAttendanceOnCourseCompleted::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SstSweep::class]);
            $this->app->booted(function (): void {
                // RN-SST-05 · RN-SST-06 · RN-SST-17 · Vencimientos, avisos y sesión mensual del comité.
                $this->app->make(Schedule::class)->command('sst:sweep')->dailyAt('01:35')->withoutOverlapping();
            });
        }
    }
}
