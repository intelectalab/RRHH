<?php

namespace App\Modules\Performance;

use App\Modules\Performance\Console\RemindPendingReviews;
use App\Modules\Performance\Infrastructure\Inbox\PendingReviewsInboxSource;
use App\Modules\Performance\Infrastructure\Subscribers\ReviewsOnTermination;
use App\Shared\Inbox\InboxRegistry;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo DES · Evaluación de desempeño (kit/docs/modulos/M-DES.md). Módulo comercial performance.
 * DES-1: campañas y población; DES-2: formularios, preguntas y escalas versionados; DES-3: red de evaluadores;
 * DES-4: ejecución con bandeja y recordatorios; DES-5: calibración; DES-6: resultados, devolución, acuse e informe.
 */
final class PerformanceServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(InboxRegistry::class)->register($this->app->make(PendingReviewsInboxSource::class));
        $this->app->make(OutboxService::class)->subscribe($this->app->make(ReviewsOnTermination::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([RemindPendingReviews::class]);
            $this->app->booted(function (): void {
                // RN-DES-08 · Recordatorio diario de evaluaciones pendientes.
                $this->app->make(Schedule::class)->command('performance:remind-reviews')->dailyAt('08:10')->withoutOverlapping();
            });
        }
    }
}
