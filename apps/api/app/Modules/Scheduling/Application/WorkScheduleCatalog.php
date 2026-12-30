<?php

namespace App\Modules\Scheduling\Application;

use App\Modules\Scheduling\Domain\CatalogItemStateMachine;
use App\Modules\Scheduling\Domain\WorkTimes;
use App\Modules\Scheduling\Infrastructure\Models\WorkSchedule;
use App\Modules\Scheduling\Infrastructure\Models\WorkScheduleDay;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Time\LocalDate;
use App\Shared\Vigencia\EffectiveDated;
use Illuminate\Support\Facades\DB;

/**
 * TUR-1 · Jornadas y horarios.
 *  - Un horario define sus días (entrada, salida, refrigerio, si cruza la medianoche) y su jornada semanal.
 *  - La jornada máxima diaria y semanal se lee de los parámetros legales por país y régimen (RN-TUR-01): si el
 *    parámetro está verificado y se supera, 422; si está «por validar», solo advierte. El horario atípico
 *    (promedios) siempre advierte.
 *  - Un horario en uso (asignado a alguien o por defecto de una política) solo admite cambiar el nombre: para
 *    cambiar sus horas se crea otro y se asigna desde una fecha (regla 2).
 *  - La asignación a un trabajador tiene vigencia: asignar desde una fecha cierra la anterior (regla 2).
 */
final class WorkScheduleCatalog
{
    public function __construct(
        private readonly CatalogItemStateMachine $machine,
        private readonly SchedulingFacts $facts,
        private readonly EffectiveDated $validity,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{schedule: WorkSchedule, warnings: list<array{code: string, message: string}>}
     */
    public function create(array $data): array
    {
        $days = $this->normalizeDays($data);
        $data['weekly_hours'] = $this->weeklyHours($data, $days);
        $warnings = $this->checkLimits($data, $days);

        $schedule = DB::transaction(function () use ($data, $days): WorkSchedule {
            $schedule = WorkSchedule::query()->create(array_intersect_key($data, array_flip(self::FIELDS)) + ['status' => 'active']);
            $this->saveDays($schedule, $days);
            $this->audit->record('work_schedule.created', 'work_schedule', $schedule->id, null, $this->auditable($schedule));

            return $schedule;
        });

        return ['schedule' => $schedule->refresh(), 'warnings' => $warnings];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{schedule: WorkSchedule, warnings: list<array{code: string, message: string}>}
     */
    public function update(WorkSchedule $schedule, array $data): array
    {
        $rules = array_diff(array_keys($data), ['name']);
        if ($rules !== [] && $this->inUse($schedule->id)) {
            throw new AyniException('conflict', 409, (string) trans('scheduling.schedule_in_use'), [], ['reason' => 'schedule_in_use']);
        }
        $merged = $data + $schedule->only(self::FIELDS);
        $days = array_key_exists('days', $data) ? $this->normalizeDays($merged) : null;
        if ($days !== null && ! array_key_exists('weekly_hours', $data)) {
            unset($merged['weekly_hours']);
            $merged['weekly_hours'] = $this->weeklyHours($merged, $days);
        }
        $warnings = $this->checkLimits($merged, $days ?? $this->days($schedule));

        DB::transaction(function () use ($schedule, $merged, $days): void {
            $before = $this->auditable($schedule);
            $schedule->fill(array_intersect_key($merged, array_flip(self::FIELDS)));
            $schedule->save();
            if ($days !== null) {
                $this->saveDays($schedule, $days);
            }
            $this->audit->record('work_schedule.updated', 'work_schedule', $schedule->id, $before, $this->auditable($schedule));
        });

        return ['schedule' => $schedule->refresh(), 'warnings' => $warnings];
    }

    public function transition(WorkSchedule $schedule, string $action, ?string $reason): WorkSchedule
    {
        if (! $this->machine->can($schedule->status, $action)) {
            throw new InvalidTransitionException($schedule->status, $this->machine->allowedActions($schedule->status));
        }
        $from = $schedule->status;
        $schedule->status = $this->machine->getNextState($schedule->status, $action);
        $schedule->archived_at = $schedule->status === 'archived' ? now() : null;
        $schedule->save();
        $this->audit->record('work_schedule.'.$action, 'work_schedule', $schedule->id, ['status' => $from], ['status' => $schedule->status], $reason);

        return $schedule;
    }

    /**
     * Asigna un horario (o la exención de marcación) a un trabajador desde una fecha: cierra el vigente.
     *
     * @param  array{work_schedule_id?: string|null, shift_pattern_id?: string|null, attendance_exempt?: bool, effective_from: string, reason?: string|null}  $data
     */
    public function assign(string $employmentId, array $data): string
    {
        if (isset($data['work_schedule_id'])) {
            $status = WorkSchedule::query()->whereKey($data['work_schedule_id'])->value('status');
            if ($status !== 'active') {
                throw new AyniException('validation_failed', 422, (string) trans('scheduling.schedule_archived'), [['field' => 'work_schedule_id', 'rule' => 'active', 'message' => (string) trans('scheduling.schedule_archived')]]);
            }
        }
        $tenant = (string) DB::table('employments')->where('id', $employmentId)->value('tenant_id');

        return DB::transaction(function () use ($employmentId, $data, $tenant): string {
            $before = $this->validity->rowAt('employment_work_schedules', ['tenant_id' => $tenant, 'employment_id' => $employmentId], $data['effective_from']);
            $values = [
                'work_schedule_id' => $data['work_schedule_id'] ?? null,
                'shift_pattern_id' => $data['shift_pattern_id'] ?? null,
                'attendance_exempt' => (bool) ($data['attendance_exempt'] ?? false),
            ];
            $id = $this->validity->change('employment_work_schedules', ['tenant_id' => $tenant, 'employment_id' => $employmentId], $values, $data['effective_from']);
            $this->audit->record('employment_work_schedule.assigned', 'employment', $employmentId,
                $before === null ? null : ['work_schedule_id' => $before->work_schedule_id, 'valid_from' => $before->valid_from],
                $values + ['valid_from' => $data['effective_from']], $data['reason'] ?? null);
            $this->outbox->record(DomainEventTypes::SCHEDULE_ASSIGNED, 'employment', $employmentId, [
                'employment_id' => $employmentId, 'work_schedule_id' => $values['work_schedule_id'], 'effective_from' => $data['effective_from'],
            ]);

            return $id;
        });
    }

    /**
     * Historia de horarios del trabajador (más reciente primero).
     *
     * @return list<array<string, mixed>>
     */
    public function employmentHistory(string $employmentId): array
    {
        $rows = DB::table('employment_work_schedules as h')->leftJoin('work_schedules as w', 'w.id', '=', 'h.work_schedule_id')
            ->leftJoin('shift_patterns as p', 'p.id', '=', 'h.shift_pattern_id')
            ->where('h.employment_id', $employmentId)->orderByDesc('h.valid_from')
            ->get(['h.id', 'h.work_schedule_id', 'w.name as work_schedule_name', 'w.weekly_hours', 'h.shift_pattern_id', 'p.name as shift_pattern_name', 'h.attendance_exempt', 'h.valid_from', 'h.valid_to']);
        $today = LocalDate::string();

        return array_values($rows->map(fn ($r): array => [
            'id' => (string) $r->id,
            'employment_id' => $employmentId,
            'work_schedule_id' => $r->work_schedule_id === null ? null : (string) $r->work_schedule_id,
            'work_schedule_name' => $r->work_schedule_name,
            'weekly_hours' => $r->weekly_hours === null ? null : self::decimal((string) $r->weekly_hours),
            'shift_pattern_id' => $r->shift_pattern_id === null ? null : (string) $r->shift_pattern_id,
            'shift_pattern_name' => $r->shift_pattern_name,
            'attendance_exempt' => (bool) $r->attendance_exempt,
            'valid_from' => substr((string) $r->valid_from, 0, 10),
            'valid_to' => $r->valid_to === null ? null : substr((string) $r->valid_to, 0, 10),
            'is_current' => substr((string) $r->valid_from, 0, 10) <= $today && ($r->valid_to === null || substr((string) $r->valid_to, 0, 10) >= $today),
        ])->all());
    }

    /**
     * Límites legales de jornada a la fecha, para configurar y explicar un horario.
     *
     * @return array<string, array{code: string, minutes: int|null, pending_validation: bool, legal_source: string|null}>
     */
    public function legalLimits(string $date, ?string $regime = null): array
    {
        $country = $this->facts->tenantCountry();

        return [
            'daily_max' => $this->facts->legalMinutes($country, SchedulingFacts::DAILY_MAX, $date, $regime),
            'weekly_max' => $this->facts->legalMinutes($country, SchedulingFacts::WEEKLY_MAX, $date, $regime),
            'min_rest' => $this->facts->legalMinutes($country, SchedulingFacts::MIN_REST, $date, $regime),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(WorkSchedule $s): array
    {
        $days = $this->days($s);

        return [
            'id' => $s->id,
            'code' => $s->code,
            'name' => $s->name,
            'kind' => $s->kind,
            'weekly_hours' => self::decimal((string) $s->weekly_hours),
            'tolerance_minutes' => $s->tolerance_minutes,
            'break_minutes' => $s->break_minutes,
            'break_is_paid' => $s->break_is_paid,
            'flex_window_minutes' => $s->flex_window_minutes,
            'holiday_calendar_id' => $s->holiday_calendar_id,
            'is_night' => $s->is_night,
            'cycle_days' => $s->cycle_days,
            'days' => $days,
            'working_days' => count(array_filter($days, fn ($d) => $d['is_working'])),
            'status' => $s->status,
            'archived_at' => $s->archived_at?->toIso8601String(),
            'in_use' => $this->inUse($s->id),
            'allowed_actions' => $this->machine->allowedActions($s->status),
            'created_at' => $s->created_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<array{day_index: int, is_working: bool, start_time: string|null, end_time: string|null, break_start: string|null, break_end: string|null, crosses_midnight: bool, expected_minutes: int}>
     */
    public function days(WorkSchedule $s): array
    {
        return array_values(WorkScheduleDay::query()->where('work_schedule_id', $s->id)->orderBy('day_index')->get()
            ->map(fn (WorkScheduleDay $d): array => [
                'day_index' => $d->day_index,
                'is_working' => $d->is_working,
                'start_time' => WorkTimes::hm($d->start_time),
                'end_time' => WorkTimes::hm($d->end_time),
                'break_start' => WorkTimes::hm($d->break_start),
                'break_end' => WorkTimes::hm($d->break_end),
                'crosses_midnight' => $d->crosses_midnight,
                'expected_minutes' => (int) $d->expected_minutes,
            ])->all());
    }

    public function inUse(string $scheduleId): bool
    {
        return DB::table('employment_work_schedules')->where('work_schedule_id', $scheduleId)->exists()
            || DB::table('time_policies')->where('work_schedule_id', $scheduleId)->whereNull('deleted_at')->exists();
    }

    /** Número decimal exacto como texto, sin ceros de más («48.00» → «48»). */
    public static function decimal(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }

    private const FIELDS = ['code', 'name', 'kind', 'weekly_hours', 'tolerance_minutes', 'break_minutes', 'break_is_paid', 'flex_window_minutes', 'holiday_calendar_id', 'is_night', 'cycle_days'];

    /**
     * Días del ciclo con sus minutos esperados. Un horario semanal tiene los 7 días (los que faltan son descanso).
     *
     * @param  array<string, mixed>  $data
     * @return list<array{day_index: int, is_working: bool, start_time: string|null, end_time: string|null, break_start: string|null, break_end: string|null, crosses_midnight: bool, expected_minutes: int}>
     */
    private function normalizeDays(array $data): array
    {
        $kind = (string) ($data['kind'] ?? 'fixed');
        $cycle = in_array($kind, ['rotating', 'atypical'], true) && isset($data['cycle_days']) ? (int) $data['cycle_days'] : 7;
        $unpaid = ($data['break_is_paid'] ?? false) ? 0 : (int) ($data['break_minutes'] ?? 0);
        /** @var array<int, array<string, mixed>> $given */
        $given = [];
        foreach ((array) ($data['days'] ?? []) as $d) {
            $index = (int) $d['day_index'];
            if ($index < 1 || $index > $cycle) {
                throw self::invalid('days', (string) trans('scheduling.day_out_of_cycle', ['cycle' => $cycle]));
            }
            $given[$index] = $d;
        }
        $out = [];
        for ($i = 1; $i <= $cycle; $i++) {
            $d = $given[$i] ?? ['is_working' => false];
            $working = (bool) ($d['is_working'] ?? (isset($d['start_time'], $d['end_time'])));
            if (! $working) {
                $out[] = ['day_index' => $i, 'is_working' => false, 'start_time' => null, 'end_time' => null, 'break_start' => null, 'break_end' => null, 'crosses_midnight' => false, 'expected_minutes' => 0];

                continue;
            }
            if (! isset($d['start_time'], $d['end_time'])) {
                throw self::invalid('days', (string) trans('scheduling.day_needs_times'));
            }
            $start = (string) $d['start_time'];
            $end = (string) $d['end_time'];
            $segments = WorkTimes::segments('2000-01-03', [[$start, $end]]);
            $break = isset($d['break_start'], $d['break_end'])
                ? WorkTimes::segments('2000-01-03', [[(string) $d['break_start'], (string) $d['break_end']]])[0]['minutes']
                : $unpaid;
            if (($data['break_is_paid'] ?? false) === true) {
                $break = 0;
            }
            $minutes = WorkTimes::minutes($segments, $break);
            if ($minutes <= 0) {
                throw self::invalid('days', (string) trans('scheduling.day_without_minutes'));
            }
            $out[] = [
                'day_index' => $i, 'is_working' => true, 'start_time' => $start, 'end_time' => $end,
                'break_start' => $d['break_start'] ?? null, 'break_end' => $d['break_end'] ?? null,
                'crosses_midnight' => WorkTimes::crossesMidnight($start, $end), 'expected_minutes' => $minutes,
            ];
        }

        return $out;
    }

    /**
     * Jornada semanal: la indicada o, si no se indica, la suma de los días (en un ciclo distinto de 7, el promedio
     * semanal del ciclo).
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{expected_minutes: int}>  $days
     */
    private function weeklyHours(array $data, array $days): string
    {
        if (isset($data['weekly_hours']) && $data['weekly_hours'] !== '') {
            return (string) $data['weekly_hours'];
        }
        $minutes = array_sum(array_column($days, 'expected_minutes'));
        $cycle = max(1, count($days));
        // Minutos del ciclo llevados a la semana, en centésimas de hora exactas (sin flotantes).
        $hundredths = intdiv($minutes * 7 * 100 + intdiv($cycle * 60, 2), $cycle * 60);

        return self::decimal(intdiv($hundredths, 100).'.'.str_pad((string) ($hundredths % 100), 2, '0', STR_PAD_LEFT));
    }

    /**
     * RN-TUR-01 · Jornada diaria y semanal frente a los parámetros legales.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{day_index: int, expected_minutes: int}>  $days
     * @return list<array{code: string, message: string}>
     */
    private function checkLimits(array $data, array $days): array
    {
        $limits = $this->legalLimits(LocalDate::string());
        $atypical = ($data['kind'] ?? null) === 'atypical';
        $warnings = [];
        $weekly = (string) $data['weekly_hours'];
        [$whole, $frac] = array_pad(explode('.', $weekly), 2, '0');
        $weeklyMinutes = (int) $whole * 60 + intdiv((int) str_pad(substr($frac, 0, 2), 2, '0') * 60, 100);
        $checks = [['weekly_max', $weeklyMinutes, 'weekly_hours']];
        $maxDay = $days === [] ? 0 : max(array_column($days, 'expected_minutes'));
        $checks[] = ['daily_max', $maxDay, 'days'];
        foreach ($checks as [$key, $value, $field]) {
            $limit = $limits[$key];
            if ($limit['pending_validation']) {
                $warnings[] = ['code' => 'legal_pending_validation', 'message' => self::legalPendingMessage((string) $limit['code'])];

                continue;
            }
            if ($value > (int) $limit['minutes']) {
                $message = (string) trans('scheduling.over_legal_'.$key, ['hours' => self::hours((int) $limit['minutes'])]);
                if (! $atypical) {
                    throw self::invalid($field, $message);
                }
                $warnings[] = ['code' => 'over_legal_'.$key, 'message' => $message];
            }
        }

        return $warnings;
    }

    /** Aviso de límite legal «por validar», con el nombre del límite y no con el código del parámetro. */
    public static function legalPendingMessage(string $code): string
    {
        $names = trans('scheduling.legal_limit_names');
        $name = is_array($names) ? ($names[$code] ?? $names['other'] ?? $code) : $code;

        return (string) trans('scheduling.legal_pending', ['name' => (string) $name]);
    }

    /**
     * @param  list<array{day_index: int, is_working: bool, start_time: string|null, end_time: string|null, break_start: string|null, break_end: string|null, crosses_midnight: bool, expected_minutes: int}>  $days
     */
    private function saveDays(WorkSchedule $schedule, array $days): void
    {
        foreach ($days as $d) {
            WorkScheduleDay::query()->updateOrCreate(['work_schedule_id' => $schedule->id, 'day_index' => $d['day_index']], $d);
        }
        // Solo un horario sin uso cambia sus días: si el ciclo se acortó, sobran filas de configuración.
        WorkScheduleDay::query()->where('work_schedule_id', $schedule->id)->where('day_index', '>', count($days))->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(WorkSchedule $s): array
    {
        return $s->only(self::FIELDS) + ['status' => $s->status, 'days' => $this->days($s)];
    }

    private static function hours(int $minutes): string
    {
        return intdiv($minutes, 60).($minutes % 60 === 0 ? '' : ':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT));
    }

    private static function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'scheduling', 'message' => $message]]);
    }
}
