<?php

namespace App\Modules\Offboarding;

use App\Modules\Offboarding\Console\SendExitSurveys;
use App\Modules\Offboarding\Infrastructure\Subscribers\OffboardingEvents;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo OFF · Offboarding (kit/docs/modulos/M-OFF.md). Módulo comercial onboarding.
 * OFF-1 proceso de salida desde el cese, OFF-2 lista de verificación por plantilla, OFF-3 entrevista y encuesta,
 * OFF-4 desactivación de accesos con acceso de ex colaborador, OFF-5 liquidación y documentos de cese en el proceso.
 */
final class OffboardingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(OutboxService::class)->subscribe($this->app->make(OffboardingEvents::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SendExitSurveys::class]);
            $this->app->booted(function (): void {
                // RN-OFF-09 · Encuestas de salida programadas para el día.
                $this->app->make(Schedule::class)->command('offboarding:send-exit-surveys')->dailyAt('08:20')->withoutOverlapping();
            });
        }
    }
}
