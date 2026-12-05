<?php

namespace App\Modules\Attendance;

use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Console\PurgeExpiredSelfies;
use App\Modules\Attendance\Infrastructure\Imports\AttendancePunchesImporter;
use App\Shared\Imports\ImportRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo ASI · Asistencia y marcación (kit/docs/modulos/M-ASI.md). Módulo comercial attendance.
 * Marcaciones inalterables (ASI-1), marcación web (ASI-2), kiosko con QR y PIN (ASI-4), sincronización sin
 * conexión (ASI-6), marcación desde la app con geocerca y selfie (ASI-3), cuadrillas (ASI-5), conectores de relojes (ASI-7) e importación (ASI-11).
 */
final class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(EmploymentClock::class);
    }

    public function boot(): void
    {
        // ASI-11 · Marcaciones importables con el motor de IMP-1.
        $this->app->make(ImportRegistry::class)->register($this->app->make(AttendancePunchesImporter::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([PurgeExpiredSelfies::class]);
            $this->app->booted(function (): void {
                // ASI-3 · Selfies de marcación con la conservación vencida.
                $this->app->make(Schedule::class)->command('attendance:purge-selfies')->dailyAt('01:15')->withoutOverlapping();
            });
        }
    }
}
