<?php

namespace App\Modules\Compliance;

use App\Modules\Compliance\Console\ComplianceDaily;
use App\Modules\Compliance\Domain\Ports\TimestampAuthority;
use App\Modules\Compliance\Infrastructure\Adapters\FakeTimestampAuthority;
use App\Modules\Compliance\Infrastructure\Calendar\ComplianceCalendarSource;
use App\Modules\Compliance\Infrastructure\Subscribers\BuildInspectionFile;
use App\Shared\Calendar\CalendarRegistry;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Cumplimiento laboral Perú (épica CUM, módulo comercial compliance): catálogo de obligaciones con regla de
 * aplicabilidad (CUM-1), tablero con semáforo explicado (CUM-2), responsables, evidencias y calendario (CUM-3), pólizas
 * Vida Ley y SCTR (CUM-4), cuota de discapacidad y lactario (CUM-5), expediente de inspección (CUM-6), casilla
 * electrónica (CUM-7) y libro inalterable encadenado por huella con sello de tiempo por adaptador (CUM-8).
 */
final class ComplianceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // CUM-8 · El sello de tiempo real va detrás del puerto; en desarrollo y pruebas, el adaptador falso.
        $this->app->bind(TimestampAuthority::class, FakeTimestampAuthority::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(OutboxService::class)->subscribe($this->app->make(BuildInspectionFile::class));
        $this->app->make(CalendarRegistry::class)->register($this->app->make(ComplianceCalendarSource::class));
        if ($this->app->runningInConsole()) {
            $this->commands([ComplianceDaily::class]);
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('compliance:daily')->dailyAt('07:10')->withoutOverlapping();
            });
        }
    }
}
