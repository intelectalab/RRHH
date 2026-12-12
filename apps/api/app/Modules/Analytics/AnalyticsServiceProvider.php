<?php

namespace App\Modules\Analytics;

use App\Modules\Analytics\Console\RefreshAnalytics;
use App\Modules\Analytics\Infrastructure\Subscribers\RefreshEmploymentFacts;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * ANA-1 a ANA-6 · Analítica: capa de datos, catálogo de indicadores, tablero ejecutivo, filtros y tableros por rol.
 */
final class AnalyticsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        // ANA-1 · Carga incremental con los eventos de la relación laboral.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(RefreshEmploymentFacts::class));

        if ($this->app->runningInConsole()) {
            $this->commands([RefreshAnalytics::class]);
            // ANA-1 · Carga completa nocturna.
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('analytics:refresh')->dailyAt('03:05')->withoutOverlapping();
            });
        }
    }
}
