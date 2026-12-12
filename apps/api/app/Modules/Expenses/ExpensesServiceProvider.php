<?php

namespace App\Modules\Expenses;

use App\Modules\Expenses\Console\SweepTravelAdvances;
use App\Modules\Expenses\Infrastructure\Subscribers\ExpensePaidOnBatchConfirmed;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de gastos y viáticos (módulo comercial expenses, M-GAS): informes con comprobante (GAS-1), categorías y
 * políticas con topes (GAS-2), aprobación jefe → finanzas (GAS-3), viáticos y anticipos (GAS-4), rendición (GAS-5),
 * reembolso por el lote de pagos y asiento contable (GAS-6).
 */
final class ExpensesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // GAS-6 · Lote de reembolso confirmado → informes pagados.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(ExpensePaidOnBatchConfirmed::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SweepTravelAdvances::class]);
            $this->app->booted(function (): void {
                // RN-GAS-05 · Plazo de rendición de anticipos.
                $this->app->make(Schedule::class)->command('expenses:sweep-advances')->dailyAt('06:45')->withoutOverlapping();
            });
        }
    }
}
