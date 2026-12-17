<?php

namespace App\Modules\Attendance;

use App\Modules\Attendance\Application\AttendanceRecordsQuery;
use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\TimeBank;
use App\Modules\Attendance\Console\CloseAttendanceDays;
use App\Modules\Attendance\Console\ExpireTimeBank;
use App\Modules\Attendance\Console\PurgeExpiredSelfies;
use App\Modules\Attendance\Infrastructure\Channels\CaptureChannelPunches;
use App\Modules\Attendance\Infrastructure\Exports\AttendanceLegalRegisterExportSource;
use App\Modules\Attendance\Infrastructure\Exports\OvertimeReportExportSource;
use App\Modules\Attendance\Infrastructure\Imports\AttendancePunchesImporter;
use App\Modules\Attendance\Infrastructure\Integrations\BiometricSyncHandler;
use App\Modules\Attendance\Infrastructure\Subscribers\RecalculateAttendanceDays;
use App\Modules\Attendance\Infrastructure\Subscribers\TimeBankCompensatoryAbsences;
use App\Modules\Attendance\Infrastructure\Workflow\AttendanceCorrectionOutcome;
use App\Modules\Attendance\Infrastructure\Workflow\OvertimeRequestOutcome;
use App\Shared\Exports\ExportRegistry;
use App\Shared\Imports\ImportRegistry;
use App\Shared\Integrations\Sync\SyncHandlerRegistry;
use App\Shared\Outbox\OutboxService;
use App\Shared\Time\AttendanceRecords;
use App\Shared\Time\ChannelPunches;
use App\Shared\Time\TimeBankBalances;
use App\Shared\Workflow\ApprovalOutcomeRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * Módulo ASI · Asistencia y marcación (kit/docs/modulos/M-ASI.md). Módulo comercial attendance.
 * Marcaciones inalterables (ASI-1), marcación web (ASI-2), kiosko con QR y PIN (ASI-4), sincronización sin
 * conexión (ASI-6), marcación desde la app con geocerca y selfie (ASI-3), cuadrillas (ASI-5), conectores de
 * relojes (ASI-7) e importación (ASI-11); cálculo diario y cierre (ASI-8), incidencias y regularización (ASI-9),
 * tablero y registro legal (ASI-10). Horas extra (BHO-1, BHO-2) y bolsa de horas (BHO-3 a BHO-5).
 */
final class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(EmploymentClock::class);
        // ASI-8 · BHO-2 · Lo calculado, para ausencias (AUS-6) y planilla (PER-3).
        $this->app->bind(AttendanceRecords::class, AttendanceRecordsQuery::class);
        // BHO-4 · Saldo de la bolsa de horas para validar ausencias compensatorias (AUS-2).
        $this->app->bind(TimeBankBalances::class, TimeBank::class);
        // WHA-5 · Marcación desde WhatsApp con la misma captura que la app.
        $this->app->bind(ChannelPunches::class, CaptureChannelPunches::class);
    }

    public function boot(): void
    {
        // INT-4 · Relojes biométricos por el marco de integraciones.
        $this->app->make(SyncHandlerRegistry::class)->register($this->app->make(BiometricSyncHandler::class));
        // ASI-11 · Marcaciones importables con el motor de IMP-1.
        $this->app->make(ImportRegistry::class)->register($this->app->make(AttendancePunchesImporter::class));
        // ASI-10 · Registro de control de asistencia exportable con el servicio común (UI-11).
        $this->app->make(ExportRegistry::class)->register($this->app->make(AttendanceLegalRegisterExportSource::class));
        // BHO-5 · Reporte de sobretiempo por unidad: pagado, compensado y pendiente.
        $this->app->make(ExportRegistry::class)->register($this->app->make(OvertimeReportExportSource::class));
        // ASI-9 · BHO-1 · WFL-4 · Decisiones del motor de aprobaciones sobre regularizaciones y horas extra.
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(AttendanceCorrectionOutcome::class));
        $this->app->make(ApprovalOutcomeRegistry::class)->register($this->app->make(OvertimeRequestOutcome::class));
        // ASI-8 · El cálculo se rehace cuando cambia una marca, un turno, el horario o una ausencia.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(RecalculateAttendanceDays::class));
        // BHO-4 · La ausencia compensatoria aprobada descuenta la bolsa; cancelada, la devuelve.
        $this->app->make(OutboxService::class)->subscribe($this->app->make(TimeBankCompensatoryAbsences::class));
        $this->loadRoutesFrom(__DIR__.'/Http/routes.php');

        if ($this->app->runningInConsole()) {
            $this->commands([CloseAttendanceDays::class, PurgeExpiredSelfies::class, ExpireTimeBank::class]);
            $this->app->booted(function (): void {
                // ASI-8 · RN-ASI-05 · Al cerrar el día: faltas y marcas incompletas de la víspera.
                $this->app->make(Schedule::class)->command('attendance:close-days')->dailyAt('01:15')->withoutOverlapping();
                // ASI-3 · Selfies de marcación con la conservación vencida.
                $this->app->make(Schedule::class)->command('attendance:purge-selfies')->dailyAt('01:45')->withoutOverlapping();
                // BHO-5 · RN-BHO-04 · Saldo vencido de la bolsa de horas a planilla.
                $this->app->make(Schedule::class)->command('time-bank:expire')->dailyAt('02:10')->withoutOverlapping();
            });
        }
    }
}
