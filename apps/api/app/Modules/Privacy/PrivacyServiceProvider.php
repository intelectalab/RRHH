<?php

namespace App\Modules\Privacy;

use App\Modules\Privacy\Console\PrivacyDaily;
use App\Modules\Privacy\Infrastructure\Exports\PrivacyInventoryExportSource;
use App\Modules\Privacy\Infrastructure\Retention\FormerEmployeeContactTarget;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Privacy\RetentionRegistry;
use App\Shared\Time\LocalDate;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Protección de datos personales (épica PRI, módulo comercial compliance; Ley 29733 y su reglamento): consentimientos
 * versionados (PRI-1), solicitudes de derechos con plazo (PRI-2), registro de tratamientos e inventario (PRI-3),
 * incidentes de seguridad (PRI-4), evaluaciones de impacto (PRI-5), retención con simulación, aprobación y retención
 * por litigio (PRI-6) e historial de accesos con descarga de datos del colaborador (PRI-7).
 */
final class PrivacyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('privacy-public', function (Request $request): Limit {
            $key = hash_hmac('sha256', (string) $request->ip(), LocalDate::string().'|'.config('app.key'));

            return Limit::perMinute((int) config('privacy.public_requests_per_minute', 10))->by('pri:'.$key);
        });
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(RetentionRegistry::class)->register($this->app->make(FormerEmployeeContactTarget::class));
        $this->app->make(ExportRegistry::class)->register($this->app->make(PrivacyInventoryExportSource::class));
        if ($this->app->runningInConsole()) {
            $this->commands([PrivacyDaily::class]);
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('privacy:daily')->dailyAt('06:50')->withoutOverlapping();
            });
        }
    }
}
