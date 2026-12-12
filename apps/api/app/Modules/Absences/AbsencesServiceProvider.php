<?php

namespace App\Modules\Absences;

use App\Modules\Absences\Application\AbsencePeriodSummary;
use App\Modules\Absences\Application\DigitalDisconnection;
use App\Modules\Absences\Application\DisciplinarySuspensionAbsences;
use App\Modules\Absences\Console\AdvanceAbsences;
use App\Modules\Absences\Infrastructure\Calendar\AbsenceCalendarSource;
use App\Modules\Absences\Infrastructure\Documents\AbsenceLinkedDocuments;
use App\Modules\Absences\Infrastructure\Home\AbsentTodayCard;
use App\Modules\Absences\Infrastructure\SelfService\AbsencesHomeCard;
use App\Modules\Absences\Infrastructure\Setup\AbsenceTypesPackComponent;
use App\Modules\Absences\Infrastructure\Time\ApprovedAbsencesQuery;
use App\Modules\Absences\Infrastructure\Workflow\AbsenceRequestOutcome;
use App\Shared\Calendar\CalendarRegistry;
use App\Shared\Documents\LinkedDocumentRegistry;
use App\Shared\Home\HomeRegistry;
use App\Shared\SelfService\HomeCardRegistry;
use App\Shared\Setup\CountryPackRegistry;
use App\Shared\Time\AbsenceIncidents;
use App\Shared\Time\ApprovedAbsences;
use App\Shared\Time\DisciplinarySuspensions;
use App\Shared\Time\DisconnectionWindow;
use App\Shared\Workflow\ApprovalOutcomeRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo AUS · Ausencias y permisos (kit/docs/modulos/M-AUS.md). Módulo comercial time_off.
 */
final class AbsencesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // AUS-2 · Asistencia y planilla consultan las ausencias aprobadas sin importar este módulo.
        $this->app->bind(ApprovedAbsences::class, ApprovedAbsencesQuery::class);
        // AUS-6 · La planilla (NOM-5) lee el resumen de ausencias del periodo por este puerto.
        $this->app->bind(AbsenceIncidents::class, AbsencePeriodSummary::class);
        // DIS-3 · RN-DIS-05 · La suspensión disciplinaria crea su ausencia sin goce.
        $this->app->bind(DisciplinarySuspensions::class, DisciplinarySuspensionAbsences::class);
        // AUS-5 · Notificaciones difiere lo no urgente fuera de la jornada de un teletrabajador.
        $this->app->bind(DisconnectionWindow::class, DigitalDisconnection::class);
    }

    public function boot(): void
    {
        // IMP-4 · Parte del paquete de país que siembra este módulo.
        $this->app->make(CountryPackRegistry::class)->register($this->app->make(AbsenceTypesPackComponent::class));
        // AUS-2 · WFL-4 · La decisión del flujo sobre una ausencia se aplica aquí al instante.
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(AbsenceRequestOutcome::class));
        // ESS-1 · Tarjeta «Mis ausencias y permisos» del inicio del colaborador.
        $this->app->make(HomeCardRegistry::class)->register($this->app->make(AbsencesHomeCard::class));
        // AUS-2 · Las ausencias aprobadas aparecen en el calendario del equipo (CFG-8).
        $this->app->make(CalendarRegistry::class)->register($this->app->make(AbsenceCalendarSource::class));
        $this->app->make(HomeRegistry::class)->register(new AbsentTodayCard);
        // DOC-1 · Los sustentos y certificados de ausencias aparecen en el legajo sin copiar el archivo.
        $this->app->make(LinkedDocumentRegistry::class)->register($this->app->make(AbsenceLinkedDocuments::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([AdvanceAbsences::class]);
            $this->app->booted(function (): void {
                // AUS-2 · Inicia y finaliza ausencias y vence las que esperan sustento, al empezar el día.
                $this->app->make(Schedule::class)->command('absences:advance')->dailyAt('00:25')->withoutOverlapping();
            });
        }
    }
}
