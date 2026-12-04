<?php

namespace App\Modules\Scheduling\Application;

use App\Modules\Scheduling\Domain\WorkTimes;
use App\Modules\Scheduling\Infrastructure\Models\ShiftAssignment;
use App\Modules\Scheduling\Infrastructure\Models\ShiftPattern;
use App\Modules\Scheduling\Infrastructure\Models\WorkSchedule;
use App\Modules\Scheduling\Infrastructure\Models\WorkScheduleDay;
use App\Shared\Time\ScheduledWork;
use App\Shared\Vigencia\EffectiveDated;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * TUR-1 · TUR-2 · TUR-4 · Implementación del puerto ScheduledWork (lo consume ASI-8 para el cálculo diario).
 * Resuelve el día en este orden: turno publicado → horario asignado con vigencia → horario por defecto de la
 * política (RN-TUR-07). Un borrador no rige (RN-TUR-04). Un feriado no espera asistencia salvo turno (RN-TUR-08).
 */
final class ScheduleResolver implements ScheduledWork
{
    public function __construct(
        private readonly SchedulingFacts $facts,
        private readonly TimePolicyCatalog $policies,
        private readonly ShiftPlanner $planner,
    ) {}

    public function day(string $employmentId, string $date): array
    {
        $policy = $this->policies->resolve($employmentId, $date);
        $policyRow = $policy['policy'] === null ? null : $this->policies->present($policy['policy'], $policy['level']);
        $facts = $this->facts->employment($employmentId, $date);
        $base = [
            'employment_id' => $employmentId, 'date' => $date, 'source' => 'none', 'work_schedule_id' => null, 'shift_id' => null,
            'shift_assignment_id' => null, 'is_rest_day' => true, 'is_holiday' => false, 'holiday_name' => null, 'attendance_expected' => false,
            'attendance_exempt' => false, 'segments' => [], 'expected_minutes' => 0, 'break_minutes' => 0,
            'tolerance_minutes' => (int) ($policyRow['tolerance_minutes'] ?? 0), 'flex_window_minutes' => null, 'generates_night_hours' => false,
            'policy' => $policyRow,
        ];
        if ($facts === null) {
            return $base;
        }

        /** @var ShiftAssignment|null $assignment */
        $assignment = ShiftAssignment::query()->where('employment_id', $employmentId)->where('work_date', $date)
            ->whereIn('status', ['published', 'changed'])->first();
        $holiday = null;
        if ($assignment !== null) {
            $holiday = $this->facts->holiday($facts['site_id'], $date);
            $shift = $assignment->shift_id === null ? null : $this->planner->shift($assignment->shift_id);
            $segments = $shift === null ? [] : ShiftCatalog::segments($shift, $date);

            return array_merge($base, [
                'source' => 'shift', 'shift_id' => $assignment->shift_id, 'shift_assignment_id' => $assignment->id,
                'is_rest_day' => $shift === null, 'is_holiday' => $holiday !== null, 'holiday_name' => $holiday['name'] ?? null,
                'attendance_expected' => $shift !== null,
                'segments' => self::bare($segments),
                'expected_minutes' => $shift === null ? 0 : WorkTimes::minutes($segments, $shift->break_minutes),
                'break_minutes' => $shift === null ? 0 : $shift->break_minutes,
                'generates_night_hours' => $shift !== null && $shift->generates_night_hours,
            ]);
        }

        [$schedule, $exempt, $source] = $this->scheduleFor($employmentId, $date, $policyRow);
        if ($schedule === null) {
            return array_merge($base, ['attendance_exempt' => $exempt]);
        }
        $holiday = $this->facts->holiday($facts['site_id'], $date, $schedule->holiday_calendar_id);
        $day = $this->scheduleDay($schedule, $employmentId, $date);
        $working = $day !== null && $day->is_working && $day->start_time !== null && $day->end_time !== null;
        $segments = $working ? WorkTimes::segments($date, [[(string) $day->start_time, (string) $day->end_time]]) : [];

        return array_merge($base, [
            'source' => $source, 'work_schedule_id' => $schedule->id,
            'is_rest_day' => ! $working, 'is_holiday' => $holiday !== null, 'holiday_name' => $holiday['name'] ?? null,
            'attendance_expected' => $working && $holiday === null && ! $exempt,
            'attendance_exempt' => $exempt,
            'segments' => self::bare($segments),
            'expected_minutes' => $working ? (int) $day->expected_minutes : 0,
            'break_minutes' => $working && ! $schedule->break_is_paid ? $schedule->break_minutes : 0,
            'tolerance_minutes' => $policyRow['tolerance_minutes'] ?? $schedule->tolerance_minutes,
            'flex_window_minutes' => $schedule->kind === 'flexible' ? $schedule->flex_window_minutes : null,
            'generates_night_hours' => $schedule->is_night,
        ]);
    }

    public function policy(string $employmentId, string $date): ?array
    {
        return $this->policies->forAttendance($employmentId, $date);
    }

    /** Minutos que el horario (no los turnos) espera en la fecha: la jornada contra la que se miden los turnos. */
    public function expectedFromSchedule(string $employmentId, string $date): int
    {
        $policy = $this->policies->resolve($employmentId, $date)['policy'];
        [$schedule] = $this->scheduleFor($employmentId, $date, $policy === null ? null : ['work_schedule_id' => $policy->work_schedule_id]);
        if ($schedule === null) {
            return 0;
        }
        $day = $this->scheduleDay($schedule, $employmentId, $date);

        return $day !== null && $day->is_working ? (int) $day->expected_minutes : 0;
    }

    /**
     * Horario vigente: el asignado al trabajador o, si no tiene, el de su política (RN-TUR-07).
     *
     * @param  array<string, mixed>|null  $policy
     * @return array{0: WorkSchedule|null, 1: bool, 2: 'schedule'|'policy'|'none'}
     */
    private function scheduleFor(string $employmentId, string $date, ?array $policy): array
    {
        $q = DB::table('employment_work_schedules')->where('employment_id', $employmentId);
        EffectiveDated::applyAsOf($q, $date);
        $own = $q->first(['work_schedule_id', 'attendance_exempt', 'valid_from']);
        $exempt = (bool) ($own->attendance_exempt ?? false);
        if ($own !== null && $own->work_schedule_id !== null) {
            /** @var WorkSchedule|null $s */
            $s = WorkSchedule::query()->withTrashed()->whereKey($own->work_schedule_id)->first();

            return [$s, $exempt, 'schedule'];
        }
        $default = $policy['work_schedule_id'] ?? null;
        if ($default !== null) {
            /** @var WorkSchedule|null $s */
            $s = WorkSchedule::query()->withTrashed()->whereKey($default)->first();

            return [$s, $exempt, 'policy'];
        }

        return [null, $exempt, 'none'];
    }

    /**
     * Día del ciclo del horario. Semanal: día de la semana (1 = lunes). Rotativo o atípico con ciclo: días
     * transcurridos desde el inicio de la vigencia de su asignación, módulo el ciclo.
     */
    private function scheduleDay(WorkSchedule $schedule, string $employmentId, string $date): ?WorkScheduleDay
    {
        $d = CarbonImmutable::parse($date);
        $index = $d->dayOfWeekIso;
        if ($schedule->cycle_days !== null && $schedule->cycle_days > 0 && in_array($schedule->kind, ['rotating', 'atypical'], true)) {
            $q = DB::table('employment_work_schedules')->where('employment_id', $employmentId)->where('work_schedule_id', $schedule->id);
            EffectiveDated::applyAsOf($q, $date);
            $anchor = $q->value('valid_from');
            $start = CarbonImmutable::parse($anchor === null ? $date : substr((string) $anchor, 0, 10));
            $index = ((int) $start->diffInDays($d)) % $schedule->cycle_days + 1;
        }

        /** @var WorkScheduleDay|null */
        return WorkScheduleDay::query()->where('work_schedule_id', $schedule->id)->where('day_index', $index)->first();
    }

    /**
     * Días que un patrón asigna en un rango a partir de un desfase (TUR-5): fecha → turno o descanso.
     *
     * @return array<string, string|null>
     */
    public static function patternDays(ShiftPattern $pattern, string $from, string $to, int $offset): array
    {
        $days = array_values((array) $pattern->pattern);
        $cycle = max(1, count($days));
        $out = [];
        foreach (ShiftPlanner::dates($from, $to) as $i => $date) {
            $d = $days[($i + $offset) % $cycle];
            $out[$date] = is_array($d) && ($d['shift_id'] ?? null) !== null ? (string) $d['shift_id'] : null;
        }

        return $out;
    }

    /**
     * @param  list<array{starts_at: string, ends_at: string, minutes: int}>  $segments
     * @return list<array{starts_at: string, ends_at: string}>
     */
    private static function bare(array $segments): array
    {
        return array_map(fn ($s) => ['starts_at' => $s['starts_at'], 'ends_at' => $s['ends_at']], $segments);
    }
}
