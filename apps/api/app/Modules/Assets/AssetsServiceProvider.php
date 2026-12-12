<?php

namespace App\Modules\Assets;

use App\Modules\Assets\Console\SweepPpeExpiry;
use App\Modules\Assets\Infrastructure\Subscribers\PpeKitOnEmploymentChanges;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de activos, EPP y uniformes (módulo comercial assets, M-ACT): inventario con ME-34 (ACT-1), asignación y
 * devolución con acta firmada (ACT-2), historial y activos por devolver en la salida (ACT-3), kit de EPP por puesto
 * (ACT-4), entregas firmadas con vencimiento y reposición (ACT-5), tallas y pedido de uniformes (ACT-6).
 */
final class AssetsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // RN-ACT-07 · Alta o cambio a un puesto con kit: tarea de entrega.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(PpeKitOnEmploymentChanges::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SweepPpeExpiry::class]);
            $this->app->booted(function (): void {
                // RN-ACT-06 · Reposición de EPP antes de vencer.
                $this->app->make(Schedule::class)->command('assets:sweep-ppe')->dailyAt('06:35')->withoutOverlapping();
            });
        }
    }
}
