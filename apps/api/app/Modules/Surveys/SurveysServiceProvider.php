<?php

namespace App\Modules\Surveys;

use App\Modules\Surveys\Infrastructure\Console\SweepSurveys;
use App\Modules\Surveys\Infrastructure\Subscribers\ExitSurveyOnOffboarding;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de clima y encuestas (módulo comercial engagement, M-ENC): constructor y plantillas (ENC-1, ENC-2),
 * distribución (ENC-3), anonimato real con umbral (ENC-4, regla 14), eNPS (ENC-5), mapa de calor (ENC-6), planes de
 * acción (ENC-7) y encuestas automáticas de ingreso, salida y pulso (ENC-8).
 */
final class SurveysServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // ENC-8 · La encuesta de salida la pide el proceso de salida (OFF-3 · RN-OFF-09).
        $this->app->make(OutboxService::class)->subscribe($this->app->make(ExitSurveyOnOffboarding::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SweepSurveys::class]);
            $this->app->booted(function (): void {
                // ENC-3 · ENC-8 · Abre, cierra, recuerda, invita por hito y lanza pulsos al empezar la jornada.
                $this->app->make(Schedule::class)->command('surveys:sweep')->dailyAt('06:40')->withoutOverlapping();
            });
        }
    }
}
