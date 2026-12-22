<?php

namespace App\Modules\Grievances;

use App\Modules\Grievances\Domain\Ports\LaborAuthorityGateway;
use App\Modules\Grievances\Infrastructure\Adapters\ManualLaborAuthorityGateway;
use App\Modules\Grievances\Infrastructure\Console\SweepGrievances;
use App\Modules\Grievances\Infrastructure\Subscribers\SubmitAuthorityCommunication;
use App\Shared\Outbox\OutboxService;
use App\Shared\Time\LocalDate;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo de denuncias, hostigamiento y disciplina (módulo comercial grievances, M-DEN y M-DIS): canal público con
 * anonimato real (DEN-1 a DEN-3), gestión del caso con acceso restringido (DEN-4, DEN-5), procedimiento de
 * hostigamiento sexual con plazos legales, comité y comunicaciones a la autoridad (DEN-6 a DEN-8) y casos disciplinarios
 * con imputación, descargos, medidas e historial (DIS-1 a DIS-4).
 */
final class GrievancesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LaborAuthorityGateway::class, ManualLaborAuthorityGateway::class);
    }

    public function boot(): void
    {
        // RN-DEN-01 · Límite del canal público sin guardar la IP: la clave es una huella con secreto del día, que el
        // almacén de límites descarta al minuto.
        RateLimiter::for('grievances-public', function (Request $request): Limit {
            $key = hash_hmac('sha256', (string) $request->ip(), LocalDate::string().'|'.config('app.key'));

            return Limit::perMinute((int) config('grievances.public_requests_per_minute', 10))->by('den:'.$key);
        });
        $this->app->make(OutboxService::class)->subscribe($this->app->make(SubmitAuthorityCommunication::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SweepGrievances::class]);
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('grievances:sweep')->dailyAt('06:20')->withoutOverlapping();
            });
        }
    }
}
