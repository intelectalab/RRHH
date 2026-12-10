<?php

namespace App\Modules\Helpdesk;

use App\Modules\Helpdesk\Console\SweepHelpdesk;
use App\Modules\Helpdesk\Infrastructure\Help\HelpEscalationRequests;
use App\Modules\Helpdesk\Infrastructure\Inbox\TicketInboxSource;
use App\Modules\Helpdesk\Infrastructure\SelfService\TicketsHomeCard;
use App\Shared\Help\HrRequests;
use App\Shared\Inbox\InboxRegistry;
use App\Shared\SelfService\HomeCardRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo ESS-5 · Solicitudes a RRHH desde el portal (en el corte comercial, dentro de core), ampliado por la mesa de
 * ayuda (HSD, módulo comercial helpdesk): formularios por tipo, colas con asignación, SLA por prioridad en horario
 * hábil, respuestas predefinidas, base de conocimiento vinculada, valoración y reportes.
 */
final class HelpdeskServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // AYU-6 · El centro de ayuda deriva consultas a RRHH como solicitudes.
        $this->app->bind(HrRequests::class, HelpEscalationRequests::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');
        $this->app->make(HomeCardRegistry::class)->register($this->app->make(TicketsHomeCard::class));
        $this->app->make(InboxRegistry::class)->register($this->app->make(TicketInboxSource::class));
        if ($this->app->runningInConsole()) {
            $this->commands([SweepHelpdesk::class]);
            $this->app->booted(function (): void {
                // HSD-2 · HSD-3 · RN-HSD-03/04/06 · Avisos y escalamiento de SLA y cierres automáticos.
                $this->app->make(Schedule::class)->command('helpdesk:sweep')->everyFifteenMinutes()->withoutOverlapping();
            });
        }
    }
}
