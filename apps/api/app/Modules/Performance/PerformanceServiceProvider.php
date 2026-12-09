<?php

namespace App\Modules\Performance;

use App\Modules\Performance\Application\CompetencyGaps;
use App\Modules\Performance\Console\RemindStaleObjectives;
use App\Modules\Performance\Console\SweepSkillValidity;
use App\Modules\Performance\Infrastructure\SelfService\ObjectivesHomeCard;
use App\Shared\SelfService\HomeCardRegistry;
use App\Shared\Talent\CompetencyLevels;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de desempeño y objetivos (módulo comercial performance): objetivos y resultados clave (M-OKR, OKR-1 a OKR-4)
 * y competencias y habilidades (M-CMP, CMP-1 a CMP-4). La evaluación de desempeño (M-DES) registra niveles de
 * competencia por el puerto CompetencyLevels.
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
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([RemindStaleObjectives::class, SweepSkillValidity::class]);
            $this->app->booted(function (): void {
                // RN-OKR-06 · Recordatorio a dueños de objetivos sin actualizar.
                $this->app->make(Schedule::class)->command('objectives:remind-stale')->dailyAt('07:20')->withoutOverlapping();
                // CMP-3 · RN-CMP-06 · Certificaciones por vencer o vencidas y validaciones por revalidar.
                $this->app->make(Schedule::class)->command('skills:sweep-validity')->dailyAt('06:50')->withoutOverlapping();
            });
        }
    }
}
