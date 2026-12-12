<?php

namespace App\Modules\Alerts;

use App\Modules\Alerts\Console\EvaluateAlerts;
use App\Modules\Alerts\Domain\AlertStateMachine;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo ALE · Alertas explicadas (motor, catálogo, bandeja por alcance y riesgo de rotación explicable).
 */
final class AlertsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AlertStateMachine::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        if ($this->app->runningInConsole()) {
            $this->commands([EvaluateAlerts::class]);
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('alerts:evaluate')->dailyAt('05:40')->withoutOverlapping();
            });
        }
    }
}
