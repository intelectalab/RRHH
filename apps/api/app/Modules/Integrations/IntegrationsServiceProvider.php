<?php

namespace App\Modules\Integrations;

use App\Modules\Integrations\Infrastructure\Calendar\CalendarSyncHandler;
use App\Modules\Integrations\Infrastructure\Console\SyncScheduledIntegrations;
use App\Modules\Integrations\Infrastructure\Subscribers\RunIntegrationSync;
use App\Modules\Integrations\Infrastructure\Subscribers\SyncAbsenceCalendarBlocks;
use App\Shared\Integrations\Sync\SyncHandlerRegistry;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo INT · Integraciones (kit/docs/modulos/M-INT.md), módulo comercial integrations. INT-1: catálogo de conectores
 * por organización con credenciales cifradas, estado, sincronizaciones y errores sobre adaptadores. Los módulos dueños
 * de los datos registran su sincronización: relojes (INT-4, Asistencia), bancos y contabilidad (INT-2, INT-3, Planilla),
 * evaluaciones y cursos externos (INT-7, Selección y Aprendizaje). INT-5 (SSO por SAML u OIDC) vive en Identidad, que es dueña de usuarios y sesiones. INT-6: calendario.
 */
final class IntegrationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SyncHandlerRegistry::class);
    }

    public function boot(): void
    {
        $this->app->make(SyncHandlerRegistry::class)->register($this->app->make(CalendarSyncHandler::class));
        $outbox = $this->app->make(OutboxService::class);
        $outbox->subscribe($this->app->make(RunIntegrationSync::class));
        $outbox->subscribe($this->app->make(SyncAbsenceCalendarBlocks::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([SyncScheduledIntegrations::class]);
            $this->app->booted(function (): void {
                $this->app->make(Schedule::class)->command('integrations:sync-scheduled')->hourlyAt(17)->withoutOverlapping();
            });
        }
    }
}
