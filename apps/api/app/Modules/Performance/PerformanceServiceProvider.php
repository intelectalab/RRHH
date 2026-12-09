<?php

namespace App\Modules\Performance;

use App\Modules\Performance\Application\CompetencyGaps;
use App\Modules\Performance\Console\FollowUpOneOnOnes;
use App\Modules\Performance\Console\RemindPendingReviews;
use App\Modules\Performance\Console\RemindStaleObjectives;
use App\Modules\Performance\Console\SweepSkillValidity;
use App\Modules\Performance\Infrastructure\Inbox\FeedbackRequestInboxSource;
use App\Modules\Performance\Infrastructure\Inbox\PendingReviewsInboxSource;
use App\Modules\Performance\Infrastructure\SelfService\ObjectivesHomeCard;
use App\Modules\Performance\Infrastructure\Subscribers\ReviewsOnTermination;
use App\Shared\Inbox\InboxRegistry;
use App\Shared\Outbox\OutboxService;
use App\Shared\SelfService\HomeCardRegistry;
use App\Shared\Talent\CompetencyLevels;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de desempeño y objetivos (módulo comercial performance): objetivos y resultados clave (M-OKR, OKR-1 a OKR-4),
 * competencias y habilidades (M-CMP, CMP-1 a CMP-4) y evaluación de desempeño (M-DES, DES-1 a DES-6). La evaluación
 * registra niveles de competencia por el puerto CompetencyLevels.
 */
final class PerformanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CompetencyLevels::class, CompetencyGaps::class);
    }

    public function boot(): void
    {
        // OKR-4 · Tarjeta «Mis objetivos» en el inicio del colaborador.
        $this->app->make(HomeCardRegistry::class)->register($this->app->make(ObjectivesHomeCard::class));
        // DES-4 · Evaluaciones pendientes en la bandeja; al cesar, las abiertas se cancelan.
        $this->app->make(InboxRegistry::class)->register($this->app->make(PendingReviewsInboxSource::class));
        // FBK-3 · Solicitudes de feedback por responder.
        $this->app->make(InboxRegistry::class)->register($this->app->make(FeedbackRequestInboxSource::class));
        $this->app->make(OutboxService::class)->subscribe($this->app->make(ReviewsOnTermination::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([RemindStaleObjectives::class, SweepSkillValidity::class, RemindPendingReviews::class, FollowUpOneOnOnes::class]);
            $this->app->booted(function (): void {
                $schedule = $this->app->make(Schedule::class);
                // RN-OKR-06 · Recordatorio a dueños de objetivos sin actualizar.
                $schedule->command('objectives:remind-stale')->dailyAt('07:20')->withoutOverlapping();
                // CMP-3 · RN-CMP-06 · Certificaciones por vencer o vencidas y validaciones por revalidar.
                $schedule->command('skills:sweep-validity')->dailyAt('06:50')->withoutOverlapping();
                // RN-DES-08 · Recordatorio diario de evaluaciones pendientes.
                $schedule->command('performance:remind-reviews')->dailyAt('08:10')->withoutOverlapping();
                // FBK-1 · FBK-2 · Series con jefe nuevo, 1:1 sin realizar y compromisos vencidos.
                $schedule->command('performance:one-on-ones')->dailyAt('08:20')->withoutOverlapping();
            });
        }
    }
}
