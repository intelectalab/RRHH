<?php

namespace App\Modules\Communications;

use App\Modules\Communications\Console\RunCommunicationsSchedule;
use App\Modules\Communications\Infrastructure\Calendar\CompanyEventCalendarSource;
use App\Modules\Communications\Infrastructure\Exports\AnnouncementReadsExportSource;
use App\Modules\Communications\Infrastructure\Inbox\PendingAcknowledgementsInboxSource;
use App\Modules\Communications\Infrastructure\Subscribers\NotifyAnnouncementAudience;
use App\Shared\Calendar\CalendarRegistry;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Inbox\InboxRegistry;
use App\Shared\Outbox\OutboxService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Comunicación interna (M-CIN, módulo comercial engagement): publicaciones segmentadas con revisión, programación,
 * vigencia y versión; lectura obligatoria con pendientes, seguimiento y evidencia; cumpleaños y aniversarios según la
 * privacidad de cada persona; eventos con inscripción en el calendario de RRHH.
 */
final class CommunicationsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(InboxRegistry::class)->register($this->app->make(PendingAcknowledgementsInboxSource::class));
        $this->app->make(CalendarRegistry::class)->register($this->app->make(CompanyEventCalendarSource::class));
        $this->app->make(ExportRegistry::class)->register($this->app->make(AnnouncementReadsExportSource::class));
        $this->app->make(OutboxService::class)->subscribe($this->app->make(NotifyAnnouncementAudience::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([RunCommunicationsSchedule::class]);
            $this->app->booted(function (): void {
                $schedule = $this->app->make(Schedule::class);
                // CIN-1 · Programadas en su fecha y vencidas al archivo.
                $schedule->command('announcements:run due')->everyFiveMinutes()->withoutOverlapping();
                // RN-CIN-07 · Recordatorio de lectura obligatoria y aviso al jefe.
                $schedule->command('announcements:run reminders')->dailyAt('09:10')->withoutOverlapping();
                // CIN-4 · Cumpleaños y aniversarios del día.
                $schedule->command('announcements:run celebrations')->dailyAt('07:05')->withoutOverlapping();
            });
        }
    }
}
