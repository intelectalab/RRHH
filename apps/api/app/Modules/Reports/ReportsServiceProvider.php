<?php

namespace App\Modules\Reports;

use App\Modules\Reports\Application\ReportService;
use App\Modules\Reports\Application\ReportSourceRegistry;
use App\Modules\Reports\Application\Sources\AbsencesSource;
use App\Modules\Reports\Application\Sources\ApplicationsSource;
use App\Modules\Reports\Application\Sources\EmploymentsSource;
use App\Modules\Reports\Application\Sources\EnrollmentsSource;
use App\Modules\Reports\Console\DeliverScheduledReports;
use App\Modules\Reports\Infrastructure\Exports\ReportExportSource;
use App\Modules\Reports\Infrastructure\Subscribers\RunExportJob;
use App\Modules\Reports\Infrastructure\Subscribers\RunQueuedReport;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Reports\SavedReportWidgets;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

final class ReportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // ANA-5 · Los tableros muestran reportes guardados por un puerto compartido.
        $this->app->bind(SavedReportWidgets::class, ReportService::class);
        // RPT-2 · Fuentes del constructor: cada módulo publica la suya (sin denuncias, disciplina ni datos médicos, RN-RPT-06).
        $this->app->singleton(ReportSourceRegistry::class, function ($app): ReportSourceRegistry {
            $registry = new ReportSourceRegistry($app->make(ModuleGate::class));
            foreach ([EmploymentsSource::class, AbsencesSource::class, EnrollmentsSource::class, ApplicationsSource::class] as $source) {
                $registry->register(new $source);
            }

            return $registry;
        });
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        // UI-11 · Las exportaciones grandes se generan en segundo plano.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(RunExportJob::class));
        // RPT-2 · RN-RPT-07 · Los reportes que superan el límite de filas, también.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(RunQueuedReport::class));
        // RPT-4 · Los reportes se exportan por el servicio común.
        $this->app->make(ExportRegistry::class)->register($this->app->make(ReportExportSource::class));

        if ($this->app->runningInConsole()) {
            $this->commands([DeliverScheduledReports::class]);
            // RPT-5 · Entregas programadas: el planificador revisa cada cinco minutos lo que vence.
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('reports:deliver-scheduled')->everyFiveMinutes()->withoutOverlapping();
            });
        }
    }
}
