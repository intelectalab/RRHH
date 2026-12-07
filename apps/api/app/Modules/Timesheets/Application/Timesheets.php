<?php

namespace App\Modules\Timesheets\Application;

use App\Modules\Timesheets\Domain\TimesheetStateMachine;
use App\Modules\Timesheets\Infrastructure\Models\Timesheet;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\BusinessRuleViolatedException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\AttendanceRecords;
use App\Shared\Workflow\ApprovalRequests;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * TSH-2 · TSH-3 · Hoja de tiempo semanal (lunes a domingo) por relación laboral (ME-18).
 *
 * - El colaborador distribuye sus horas por proyecto, tarea y día; solo imputa a proyectos activos de los que es
 *   miembro en esa fecha (RN-TSH-02). Puede copiar la semana anterior.
 * - La hoja compara cada día con lo trabajado según asistencia (puerto AttendanceRecords): si la diferencia supera
 *   la tolerancia (hojas_tiempo.tolerancia_minutos) se advierte y no se envía sin justificación (RN-TSH-01).
 * - Enviada, la aprueba o la devuelve con motivo el jefe, RRHH o el responsable de un proyecto de la hoja; con un
 *   flujo «timesheet» publicado, decide el centro de aprobaciones (WFL-2). Aprobada no se edita sin devolverla
 *   (RN-TSH-03); al aprobarse se costea (TSH-4) y al cerrar la planilla se bloquea (RN-TSH-05).
 */
final class Timesheets
{
    public const SUBJECT_TYPE = 'timesheet';

    public function __construct(
        private readonly TimesheetStateMachine $machine,
        private readonly ProjectChargeability $chargeability,
        private readonly ProjectCosting $costing,
        private readonly AttendanceRecords $attendance,
        private readonly ParameterResolver $parameters,
        private readonly ApprovalRequests $approvals,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
    ) {}

    /** Lunes de la semana de la fecha. */
    public static function weekStart(string $date): string
    {
        return CarbonImmutable::parse($date)->startOfWeek(CarbonImmutable::MONDAY)->toDateString();
    }

    public function open(string $employmentId, string $date, bool $copyPrevious, ?string $userId): Timesheet
    {
        $start = self::weekStart($date);
        $end = CarbonImmutable::parse($start)->addDays(6)->toDateString();
        if (Timesheet::query()->where('employment_id', $employmentId)->where('period_start', $start)->exists()) {
            throw new AyniException('timesheet_exists', 409, (string) trans('timesheets.sheets.exists', ['date' => $start]));
        }

        return DB::transaction(function () use ($employmentId, $start, $end, $copyPrevious): Timesheet {
            $sheet = Timesheet::query()->create(['employment_id' => $employmentId, 'period_start' => $start, 'period_end' => $end, 'status' => 'open', 'total_hours' => '0']);
            if ($copyPrevious) {
                $previous = Timesheet::query()->where('employment_id', $employmentId)->where('period_start', '<', $start)->orderByDesc('period_start')->first();
                if ($previous instanceof Timesheet) {
                    $shift = (int) CarbonImmutable::parse($previous->day('period_start'))->diffInDays(CarbonImmutable::parse($start));
                    $lines = [];
                    foreach (DB::table('timesheet_entries')->where('timesheet_id', $previous->id)->get() as $e) {
                        $day = CarbonImmutable::parse((string) $e->work_date)->addDays($shift)->toDateString();
                        // Solo lo que sigue siendo imputable en la nueva semana (RN-TSH-02).
                        if ($this->chargeability->reason($employmentId, (string) $e->project_id, $e->project_task_id === null ? null : (string) $e->project_task_id, $day) === null) {
                            $lines[] = ['project_id' => (string) $e->project_id, 'project_task_id' => $e->project_task_id, 'work_date' => $day, 'hours' => (string) $e->hours, 'notes' => $e->notes];
                        }
                    }
                    $this->write($sheet, $lines);
                }
            }
            $this->audit->record('timesheet.opened', self::SUBJECT_TYPE, (string) $sheet->id, null, ['employment_id' => $employmentId, 'period_start' => $start, 'copied' => $copyPrevious], null);

            return $sheet->refresh();
        });
    }

    /**
     * Reemplaza las horas de la hoja (solo abierta o devuelta).
     *
     * @param  list<array{project_id: string, project_task_id?: string|null, work_date: string, hours: string|int|float, notes?: string|null}>  $entries
     */
    public function update(Timesheet $sheet, array $entries, ?string $justification): Timesheet
    {
        return DB::transaction(function () use ($sheet, $entries, $justification): Timesheet {
            $locked = Timesheet::query()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();
            if (! TimesheetStateMachine::editable((string) $locked->status)) {
                throw new AyniException('invalid_transition', 409, (string) trans('timesheets.sheets.not_editable'), [], [
                    'current_status' => $locked->status, 'allowed_actions' => $this->machine->allowedActions((string) $locked->status),
                ]);
            }
            $before = $this->snapshot($locked);
            $lines = [];
            $perDay = [];
            foreach ($entries as $i => $e) {
                $date = (string) $e['work_date'];
                if ($date < $locked->day('period_start') || $date > $locked->day('period_end')) {
                    throw ValidationException::withMessages(["entries.{$i}.work_date" => [(string) trans('timesheets.sheets.outside_period')]]);
                }
                $hours = BigDecimal::of((string) $e['hours'])->toScale(2, RoundingMode::HALF_UP);
                if ($hours->isNegativeOrZero() || $hours->isGreaterThan(24)) {
                    throw ValidationException::withMessages(["entries.{$i}.hours" => [(string) trans('timesheets.sheets.hours_invalid')]]);
                }
                $task = isset($e['project_task_id']) && $e['project_task_id'] !== '' ? (string) $e['project_task_id'] : null;
                $this->chargeability->assert((string) $locked->employment_id, (string) $e['project_id'], $task, $date);
                $perDay[$date] = ($perDay[$date] ?? BigDecimal::zero())->plus($hours);
                if ($perDay[$date]->isGreaterThan(24)) {
                    throw ValidationException::withMessages(["entries.{$i}.hours" => [(string) trans('timesheets.sheets.day_over_24', ['date' => $date])]]);
                }
                $lines[] = ['project_id' => (string) $e['project_id'], 'project_task_id' => $task, 'work_date' => $date, 'hours' => (string) $hours, 'notes' => $e['notes'] ?? null];
            }
            $this->write($locked, $lines);
            if ($justification !== null) {
                $locked->justification = $justification === '' ? null : $justification;
                $locked->save();
            }
            $this->audit->record('timesheet.updated', self::SUBJECT_TYPE, (string) $locked->id, $before, $this->snapshot($locked->refresh()), null);

            return $locked;
        });
    }

    /**
     * RN-TSH-01 · Por día: horas imputadas, trabajadas según asistencia, ausencias o feriados (no imputables) y si la
     * diferencia supera la tolerancia.
     *
     * @return array{tolerance_minutes: int, attendance_active: bool, days: list<array{date: string, imputed_minutes: int, worked_minutes: int|null, attendance_status: string|null, difference_minutes: int|null, exceeds: bool}>, requires_justification: bool}
     */
    public function comparison(Timesheet $sheet): array
    {
        $legalEntity = DB::table('employments')->where('id', $sheet->employment_id)->value('legal_entity_id');
        $tolerance = (int) ($this->parameters->value('hojas_tiempo.tolerancia_minutos', $legalEntity === null ? null : (string) $legalEntity) ?? 30);
        $active = $this->attendance->isActive();
        $worked = $active ? $this->attendance->days((string) $sheet->employment_id, $sheet->day('period_start'), $sheet->day('period_end')) : [];
        $imputed = DB::table('timesheet_entries')->where('timesheet_id', $sheet->id)->groupBy('work_date')
            ->selectRaw('work_date, sum(hours) as hours')->pluck('hours', 'work_date')
            ->mapWithKeys(fn ($h, $d): array => [substr((string) $d, 0, 10) => BigDecimal::of((string) $h)->multipliedBy(60)->toScale(0, RoundingMode::HALF_UP)->toInt()])->all();
        $days = [];
        $requires = false;
        for ($d = CarbonImmutable::parse($sheet->day('period_start')); $d->toDateString() <= $sheet->day('period_end'); $d = $d->addDay()) {
            $date = $d->toDateString();
            $att = $worked[$date] ?? null;
            $minutes = (int) ($imputed[$date] ?? 0);
            $diff = $att === null ? null : $minutes - (int) $att['worked_minutes'];
            $exceeds = $diff !== null && abs($diff) > $tolerance;
            $requires = $requires || $exceeds;
            $days[] = ['date' => $date, 'imputed_minutes' => $minutes, 'worked_minutes' => $att === null ? null : (int) $att['worked_minutes'],
                'attendance_status' => $att['status'] ?? null, 'difference_minutes' => $diff, 'exceeds' => $exceeds];
        }

        return ['tolerance_minutes' => $tolerance, 'attendance_active' => $active, 'days' => $days, 'requires_justification' => $requires];
    }

    public function submit(Timesheet $sheet, ?string $justification, ?string $userId): Timesheet
    {
        $this->machine->getNextState((string) $sheet->status, TimesheetStateMachine::SUBMIT);
        if (! DB::table('timesheet_entries')->where('timesheet_id', $sheet->id)->exists()) {
            throw new AyniException('timesheet_empty', 422, (string) trans('timesheets.sheets.empty'));
        }
        $justification = $justification !== null && trim($justification) !== '' ? trim($justification) : $sheet->justification;
        if ($this->comparison($sheet)['requires_justification'] && ($justification === null || trim($justification) === '')) {
            throw new AyniException('timesheet_difference_unjustified', 422, (string) trans('timesheets.sheets.difference_unjustified'));
        }

        return DB::transaction(function () use ($sheet, $justification, $userId): Timesheet {
            $locked = Timesheet::query()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();
            $next = $this->machine->getNextState((string) $locked->status, TimesheetStateMachine::SUBMIT);
            $before = $this->snapshot($locked);
            $locked->fill(['status' => $next, 'submitted_at' => now(), 'justification' => $justification, 'decided_by_user_id' => null, 'decision_reason' => null, 'workflow_instance_id' => null])->save();
            $this->audit->record('timesheet.submitted', self::SUBJECT_TYPE, (string) $locked->id, $before, $this->snapshot($locked), null);
            $this->outbox->record(DomainEventTypes::TIMESHEET_SUBMITTED, self::SUBJECT_TYPE, (string) $locked->id, [
                'timesheet_id' => (string) $locked->id, 'employment_id' => (string) $locked->employment_id, 'period_start' => $locked->day('period_start'),
            ]);
            if ($userId !== null) {
                try {
                    $approval = DB::transaction(fn (): string => $this->approvals->start(self::SUBJECT_TYPE, (string) $locked->id, $userId, [
                        'employment_id' => (string) $locked->employment_id, 'period_start' => $locked->day('period_start'), 'total_hours' => (string) $locked->total_hours,
                    ]));
                    $locked->refresh();
                    $locked->workflow_instance_id = $approval;
                    $locked->save();
                } catch (BusinessRuleViolatedException) {
                    // Sin flujo publicado (RN-WFL-01): decide el jefe, RRHH o el responsable de un proyecto de la hoja.
                }
            }

            return $locked->refresh();
        });
    }

    public function approve(Timesheet $sheet, ?string $userId, bool $byFlow = false): Timesheet
    {
        return DB::transaction(function () use ($sheet, $userId, $byFlow): Timesheet {
            $locked = Timesheet::query()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();
            $next = $this->machine->getNextState((string) $locked->status, TimesheetStateMachine::APPROVE);
            $this->assertNotManagedByFlow($locked, $byFlow);
            $before = $this->snapshot($locked);
            // TSH-4 · Al aprobarse, cada línea queda costeada con el costo por hora de su fecha.
            $this->costing->cost($locked);
            $locked->fill(['status' => $next, 'approved_at' => now(), 'decided_by_user_id' => $userId, 'decision_reason' => null])->save();
            $this->audit->record('timesheet.approved', self::SUBJECT_TYPE, (string) $locked->id, $before, $this->snapshot($locked), null);
            $this->outbox->record(DomainEventTypes::TIMESHEET_APPROVED, self::SUBJECT_TYPE, (string) $locked->id, [
                'timesheet_id' => (string) $locked->id, 'employment_id' => (string) $locked->employment_id, 'period_start' => $locked->day('period_start'),
            ]);

            return $locked->refresh();
        });
    }

    /** Devolver con motivo (enviada o aprobada): el titular la corrige y la vuelve a enviar. */
    public function reject(Timesheet $sheet, ?string $userId, ?string $reason, bool $byFlow = false): Timesheet
    {
        $reason = $reason === null ? '' : trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => [(string) trans('timesheets.sheets.reason_required')]]);
        }

        return DB::transaction(function () use ($sheet, $userId, $reason, $byFlow): Timesheet {
            $locked = Timesheet::query()->whereKey($sheet->id)->lockForUpdate()->firstOrFail();
            $next = $this->machine->getNextState((string) $locked->status, TimesheetStateMachine::REJECT);
            if ((string) $locked->status === 'submitted') {
                $this->assertNotManagedByFlow($locked, $byFlow);
            }
            $before = $this->snapshot($locked);
            $locked->fill(['status' => $next, 'approved_at' => null, 'decided_by_user_id' => $userId, 'decision_reason' => $reason])->save();
            $this->audit->record('timesheet.returned', self::SUBJECT_TYPE, (string) $locked->id, $before, $this->snapshot($locked), $reason);
            $this->outbox->record(DomainEventTypes::TIMESHEET_RETURNED, self::SUBJECT_TYPE, (string) $locked->id, [
                'timesheet_id' => (string) $locked->id, 'employment_id' => (string) $locked->employment_id, 'period_start' => $locked->day('period_start'), 'reason' => $reason,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * RN-TSH-05 · Al cerrar la planilla, las hojas aprobadas de la empresa hasta el fin del periodo quedan bloqueadas.
     */
    public function lockUntil(string $legalEntityId, string $endsOn): int
    {
        $ids = Timesheet::query()->where('status', 'approved')->where('period_end', '<=', $endsOn)
            ->whereIn('employment_id', DB::table('employments')->where('legal_entity_id', $legalEntityId)->select('id'))->pluck('id');
        $count = 0;
        foreach ($ids as $id) {
            DB::transaction(function () use ($id, &$count): void {
                $locked = Timesheet::query()->whereKey($id)->lockForUpdate()->first();
                if ($locked instanceof Timesheet && $this->machine->can((string) $locked->status, TimesheetStateMachine::LOCK)) {
                    $before = $this->snapshot($locked);
                    $locked->fill(['status' => $this->machine->getNextState((string) $locked->status, TimesheetStateMachine::LOCK), 'locked_at' => now()])->save();
                    $this->audit->record('timesheet.locked', self::SUBJECT_TYPE, (string) $locked->id, $before, $this->snapshot($locked), null);
                    $count++;
                }
            });
        }

        return $count;
    }

    /**
     * ¿Alguna de las relaciones laborales indicadas es responsable de un proyecto con horas en la hoja?
     *
     * @param  array<int, string>  $employmentIds
     */
    public function managesProjectOf(Timesheet $sheet, array $employmentIds): bool
    {
        if ($employmentIds === []) {
            return false;
        }

        return DB::table('timesheet_entries as e')->join('projects as p', 'p.id', '=', 'e.project_id')->where('e.timesheet_id', $sheet->id)
            ->whereIn('p.manager_employment_id', $employmentIds)->exists();
    }

    /**
     * @param  list<array{project_id: string, project_task_id: string|null, work_date: string, hours: string, notes: string|null}>  $lines
     */
    private function write(Timesheet $sheet, array $lines): void
    {
        $tenant = TenancyScope::requireTenant();
        $existing = DB::table('timesheet_entries')->where('timesheet_id', $sheet->id)->get()
            ->keyBy(fn ($e): string => $e->project_id.'|'.($e->project_task_id ?? '').'|'.substr((string) $e->work_date, 0, 10));
        $merged = [];
        foreach ($lines as $l) {
            $key = $l['project_id'].'|'.($l['project_task_id'] ?? '').'|'.$l['work_date'];
            if (isset($merged[$key])) {
                $merged[$key]['hours'] = (string) BigDecimal::of($merged[$key]['hours'])->plus($l['hours']);

                continue;
            }
            $merged[$key] = $l;
        }
        foreach ($merged as $key => $l) {
            $row = $existing->get($key);
            if ($row !== null) {
                DB::table('timesheet_entries')->where('id', $row->id)->update(['hours' => $l['hours'], 'notes' => $l['notes'], 'cost_amount' => null, 'hourly_cost' => null, 'cost_source' => null]);
            } else {
                DB::table('timesheet_entries')->insert(['tenant_id' => $tenant, 'timesheet_id' => $sheet->id, 'project_id' => $l['project_id'],
                    'project_task_id' => $l['project_task_id'], 'work_date' => $l['work_date'], 'hours' => $l['hours'], 'notes' => $l['notes']]);
            }
        }
        // Las líneas que el colaborador quitó de su hoja abierta o devuelta (borrador) se retiran.
        $remove = $existing->filter(fn ($e, $key): bool => ! isset($merged[$key]))->pluck('id')->all();
        if ($remove !== []) {
            DB::table('timesheet_entries')->whereIn('id', $remove)->delete();
        }
        $total = DB::table('timesheet_entries')->where('timesheet_id', $sheet->id)->sum('hours');
        $sheet->total_hours = (string) BigDecimal::of((string) $total)->toScale(2);
        $sheet->save();
    }

    private function assertNotManagedByFlow(Timesheet $sheet, bool $byFlow): void
    {
        if (! $byFlow && $sheet->workflow_instance_id !== null) {
            throw new AyniException('managed_by_flow', 409, (string) trans('timesheets.sheets.managed_by_flow'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Timesheet $s): array
    {
        return ['status' => $s->status, 'total_hours' => (string) $s->total_hours, 'justification' => $s->justification, 'decision_reason' => $s->decision_reason];
    }
}
