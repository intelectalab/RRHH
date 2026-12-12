<?php

namespace App\Modules\Unions;

use App\Modules\Unions\Application\UnionCharges;
use App\Modules\Unions\Console\UnionsDaily;
use App\Modules\Unions\Infrastructure\Exports\UnionDuesExportSource;
use App\Modules\Unions\Infrastructure\Subscribers\UnionLifecycle;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Outbox\OutboxService;
use App\Shared\Payroll\UnionPayrollCharges;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Relaciones sindicales (épica SIN, módulo comercial compliance): sindicatos y afiliación sensible (SIN-1), cuota
 * sindical en planilla por el puerto UnionPayrollCharges (SIN-2), licencias sindicales con cupo (SIN-3) y convenios
 * colectivos con cláusulas que la planilla aplica a su ámbito (SIN-4).
 */
final class UnionsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(UnionPayrollCharges::class, UnionCharges::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(OutboxService::class)->subscribe($this->app->make(UnionLifecycle::class));
        $this->app->make(ExportRegistry::class)->register($this->app->make(UnionDuesExportSource::class));
        if ($this->app->runningInConsole()) {
            $this->commands([UnionsDaily::class]);
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('unions:daily')->dailyAt('06:35')->withoutOverlapping();
            });
        }
    }
}
