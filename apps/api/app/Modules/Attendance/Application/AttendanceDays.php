<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\DayCalculator;
use App\Modules\Attendance\Infrastructure\Models\AttendanceDay;
use App\Modules\Attendance\Infrastructure\Models\AttendanceIncident;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\LegalParameters\LegalParameters;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Time\ApprovedAbsences;
use App\Shared\Time\ScheduledWork;
use App\Shared\Vigencia\EffectiveDated;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ASI-8 · Cálculo diario de asistencia por trabajador y fecha.
 *
 * Reúne lo esperado (puerto ScheduledWork: turno publicado, horario con vigencia o el de la política, feriados y
 * tolerancia de la política vigente), las marcas que cuentan (última versión, sin anuladas ni duplicadas), las
 * ausencias aprobadas (puerto ApprovedAbsences) y las reglas (redondeo y franja nocturna de la política o de los
 * parámetros) y deja el resultado en attendance_days con su explicación, sus incidencias y el sobretiempo por
 * calificar (BHO-2).
 *
 * - Idempotente: la huella de las entradas (inputs_hash) evita reescribir un día que no cambió.
 * - Turno que cruza la medianoche: sus marcas hasta el fin del turno más asistencia.margen_turno_minutos (o hasta
 *   la mitad del hueco con el siguiente turno, si es menor) pertenecen al día de inicio.
 * - Un día de un periodo de asistencia cerrado (RN-ASI-13) no se reescribe: se devuelve con locked=true.
 * - Un periodo de planilla ya cerrado no se toca: la planilla siguiente toma la diferencia (PER-3).
 */
final class AttendanceDays
{
    public function __construct(
        private readonly ScheduledWork $schedule,
        private readonly ApprovedAbsences $absences,
        private readonly PunchLedger $ledger,
        private readonly EmploymentClock $clock,
        private readonly ParameterResolver $parameters,
        private readonly LegalParameters $legal,
        private readonly OvertimeQualifier $overtime,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @return array{day: AttendanceDay, changed: bool, locked: bool}
     */
    public function calculate(string $employmentId, string $date): array
    {
        $existing = AttendanceDay::query()->where('employment_id', $employmentId)->where('work_date', $date)->first();
        if ($existing instanceof AttendanceDay && (bool) $existing->is_locked) {
            return ['day' => $existing, 'changed' => false, 'locked' => true];
        }
        $inputs = $this->inputs($employmentId, $date);
        $hash = hash('sha256', (string) json_encode($inputs));
        if ($existing instanceof AttendanceDay && $existing->inputs_hash === $hash) {
            return ['day' => $existing, 'changed' => false, 'locked' => false];
        }
        $result = DayCalculator::compute($inputs['expected'], $inputs['punches'], $inputs['absences'], $inputs['rules']);

        $day = DB::transaction(function () use ($existing, $employmentId, $date, $inputs, $result, $hash): AttendanceDay {
            $day = $existing ?? new AttendanceDay(['employment_id' => $employmentId, 'work_date' => $date]);
            $tz = $inputs['timezone'];
            $day->fill([
                'shift_id' => $inputs['expected']['shift_id'],
                'site_id' => $inputs['site_id'],
                'scheduled_minutes' => $result['scheduled_minutes'],
                'worked_minutes' => $result['worked_minutes'],
                'break_minutes' => $result['break_minutes'],
                'late_minutes' => $result['late_minutes'],
                'early_leave_minutes' => $result['early_leave_minutes'],
                'overtime_minutes' => $result['overtime_minutes'],
                'night_minutes' => $result['night_minutes'],
                'holiday_worked' => $result['holiday_worked'],
                'rest_day_worked' => $result['rest_day_worked'],
                'is_exempt' => $result['is_exempt'],
                'status' => $result['status'],
                'absence_request_id' => $result['absence_request_id'],
                'first_in_at' => $result['first_in'] === null ? null : CarbonImmutable::parse((string) $result['first_in'], $tz)->utc(),
                'last_out_at' => $result['last_out'] === null ? null : CarbonImmutable::parse((string) $result['last_out'], $tz)->utc(),
                'inputs_hash' => $hash,
                'computed_at' => now(),
                'detail' => [
                    'source' => $inputs['expected']['source'],
                    'segments' => $inputs['expected']['segments'],
                    'expected_minutes' => $inputs['expected']['expected_minutes'],
                    'tolerance_minutes' => $inputs['expected']['tolerance_minutes'],
                    'is_holiday' => $inputs['expected']['is_holiday'],
                    'holiday_name' => $inputs['expected']['holiday_name'],
                    'policy_id' => $inputs['policy_id'],
                    'rules' => $inputs['rules'],
                    'punch_ids' => array_column($inputs['punches'], 'id'),
                    'absence_ids' => $inputs['absence_ids'],
                    'notes' => $result['notes'],
                    'window' => $inputs['window'],
                    'timezone' => $tz,
                ],
            ]);
            $day->save();
            $this->syncIncidents($day, $result['incidents']);
            // Una falta justificada deja el día como justificado aunque se vuelva a calcular.
            if ($day->status === 'absent' && AttendanceIncident::query()->where('attendance_day_id', $day->id)->where('kind', 'absence')
                ->whereIn('status', ['justified', 'dismissed'])->exists()) {
                $day->status = 'justified';
                $day->save();
            }
            $this->overtime->sync($day, $inputs['policy']);
            $this->outbox->record(DomainEventTypes::ATTENDANCE_DAY_CALCULATED, 'attendance_day', (string) $day->id, [
                'attendance_day_id' => (string) $day->id, 'employment_id' => $day->employment_id, 'date' => $this->dateOf($day),
                'status' => (string) $day->status, 'worked_minutes' => (int) $day->worked_minutes,
            ]);
            if ($day->status === 'absent' && ($existing === null || $existing->status !== 'absent')) {
                $this->outbox->record(DomainEventTypes::ATTENDANCE_ABSENCE_DETECTED, 'attendance_day', (string) $day->id, [
                    'attendance_day_id' => (string) $day->id, 'employment_id' => $day->employment_id, 'date' => $this->dateOf($day),
                ]);
            }

            return $day->refresh();
        });

        return ['day' => $day, 'changed' => true, 'locked' => false];
    }

    /**
     * BHO-1 · Una decisión sobre horas extra no cambia las entradas del día: solo se vuelve a calificar su
     * sobretiempo (BHO-2). Un día de un periodo cerrado no se toca.
     */
    public function requalify(string $employmentId, string $date): void
    {
        $day = AttendanceDay::query()->where('employment_id', $employmentId)->where('work_date', $date)->first();
        if (! $day instanceof AttendanceDay || (bool) $day->is_locked) {
            return;
        }
        DB::transaction(fn () => $this->overtime->sync($day, $this->policyFlags($employmentId, $date)));
    }

    /**
     * @return array{overtime_requires_approval: bool, overtime_compensation: string}|null
     */
    private function policyFlags(string $employmentId, string $date): ?array
    {
        $policy = $this->schedule->policy($employmentId, $date);

        return $policy === null ? null : [
            'overtime_requires_approval' => (bool) ($policy['overtime_requires_approval'] ?? true),
            'overtime_compensation' => (string) ($policy['overtime_compensation'] ?? 'pay'),
        ];
    }

    /**
     * Recalcula un rango de fechas (máximo 62 días) de una relación; no pasa de hoy.
     *
     * @return array{days: int, changed: int, locked: int}
     */
    public function calculateRange(string $employmentId, string $from, string $to): array
    {
        $today = $this->clock->dayBounds($employmentId)[2];
        $to = min($to, $today);
        $stats = ['days' => 0, 'changed' => 0, 'locked' => 0];
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            $r = $this->calculate($employmentId, $d->toDateString());
            $stats['days']++;
            $stats['changed'] += $r['changed'] ? 1 : 0;
            $stats['locked'] += $r['locked'] ? 1 : 0;
        }

        return $stats;
    }

    /**
     * Fecha de asistencia a la que pertenece una marca: la del día local o la anterior si cae dentro de la ventana
     * de un turno que cruzó la medianoche.
     */
    public function dateOfPunch(string $employmentId, CarbonImmutable $at): string
    {
        $tz = $this->clock->of($employmentId, $at)['timezone'];
        $local = $at->setTimezone($tz)->toDateString();
        $previous = CarbonImmutable::parse($local)->subDay()->toDateString();
        $window = $this->window($employmentId, $previous, $tz);

        return $at->lessThan($window[1]) ? $previous : $local;
    }

    /**
     * Todo lo que entra al cálculo, en una forma estable (su huella decide si hay que recalcular).
     *
     * @return array{expected: array<string, mixed>, punches: list<array{id: string, kind: string, at: string, observations: list<string>}>, absences: array{full_day: array{id: string, type_code: string}|null, hourly: list<array{id: string, start_time: string|null, end_time: string|null, minutes: int}>}, rules: array{rounding: int, night: array{0: string, 1: string}|null, min_overtime: int, day_closed: bool}, absence_ids: list<string>, site_id: string|null, timezone: string, window: array{0: string, 1: string}, policy_id: string|null, policy: array<string, mixed>|null}
     */
    private function inputs(string $employmentId, string $date): array
    {
        $clock = $this->clock->of($employmentId, CarbonImmutable::parse($date.' 12:00:00'));
        $tz = $clock['timezone'];
        $expected = $this->schedule->day($employmentId, $date);
        $policy = $this->schedule->policy($employmentId, $date);
        [$start, $end] = $this->window($employmentId, $date, $tz);

        $punches = [];
        foreach ($this->ledger->effective($employmentId, $start, $end) as $p) {
            /** @var AttendancePunch $p */
            $punches[] = [
                'id' => (string) $p->id,
                'kind' => (string) $p->kind,
                'at' => CarbonImmutable::parse($p->punched_at)->setTimezone($tz)->format('Y-m-d\TH:i:s'),
                'observations' => $this->ledger->observations($p),
            ];
        }

        $full = null;
        $hourly = [];
        $ids = [];
        foreach ($this->absences->on($employmentId, $date) as $a) {
            if (! $a['affects_attendance']) {
                continue;
            }
            $ids[] = $a['id'];
            if ($a['unit'] === 'hours') {
                $minutes = $a['start_time'] !== null && $a['end_time'] !== null
                    ? (int) CarbonImmutable::parse($date.' '.$a['start_time'])->diffInMinutes(CarbonImmutable::parse($date.' '.$a['end_time']))
                    : 0;
                $hourly[] = ['id' => $a['id'], 'start_time' => $a['start_time'] === null ? null : substr($a['start_time'], 0, 5),
                    'end_time' => $a['end_time'] === null ? null : substr($a['end_time'], 0, 5), 'minutes' => $minutes];
            } elseif ($full === null) {
                $full = ['id' => $a['id'], 'type_code' => $a['absence_type_code']];
            }
        }

        $entity = $clock['legal_entity_id'];
        $rounding = $policy['rounding_minutes'] ?? null;
        $rounding ??= (int) $this->parameters->value('asistencia.redondeo_minutos', $entity, $date);

        return [
            'expected' => [
                'date' => $date,
                'source' => $expected['source'],
                'shift_id' => $expected['shift_id'],
                'is_rest_day' => $expected['is_rest_day'],
                'is_holiday' => $expected['is_holiday'],
                'holiday_name' => $expected['holiday_name'],
                'attendance_expected' => $expected['attendance_expected'],
                'attendance_exempt' => $expected['attendance_exempt'],
                'segments' => array_map(fn (array $s): array => ['starts_at' => $s['starts_at'], 'ends_at' => $s['ends_at']], $expected['segments']),
                'expected_minutes' => $expected['expected_minutes'],
                'tolerance_minutes' => $expected['tolerance_minutes'],
                'flex_window_minutes' => $expected['flex_window_minutes'],
            ],
            'punches' => $punches,
            'absences' => ['full_day' => $full, 'hourly' => $hourly],
            'rules' => [
                'rounding' => (int) $rounding,
                'night' => $this->nightWindow($employmentId, $date, $policy),
                'min_overtime' => (int) ($policy['min_overtime_minutes'] ?? 0),
                'day_closed' => CarbonImmutable::now()->greaterThanOrEqualTo($end),
            ],
            'absence_ids' => $ids,
            'site_id' => $clock['site_id'],
            'timezone' => $tz,
            'window' => [$start->toIso8601String(), $end->toIso8601String()],
            'policy_id' => isset($policy['id']) ? (string) $policy['id'] : null,
            'policy' => $this->policyFlags($employmentId, $date),
        ];
    }

    /**
     * Ventana (UTC) de las marcas que pertenecen a la fecha: [inicio, fin).
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function window(string $employmentId, string $date, string $tz): array
    {
        $margin = (int) $this->parameters->value('asistencia.margen_turno_minutos', $this->clock->of($employmentId, CarbonImmutable::parse($date))['legal_entity_id'], $date);
        $day = CarbonImmutable::parse($date, $tz)->startOfDay();
        $next = $day->addDay();
        $previous = $day->subDay()->toDateString();
        $start = $this->boundary($employmentId, $previous, $date, $tz, $margin) ?? $day;
        $end = $this->boundary($employmentId, $date, $next->toDateString(), $tz, $margin) ?? $next;

        return [$start->utc(), $end->utc()];
    }

    /**
     * Límite entre la fecha $a y la siguiente $b cuando la jornada de $a cruza la medianoche; null si no la cruza.
     */
    private function boundary(string $employmentId, string $a, string $b, string $tz, int $margin): ?CarbonImmutable
    {
        $segments = $this->schedule->day($employmentId, $a)['segments'];
        if ($segments === []) {
            return null;
        }
        $endA = CarbonImmutable::parse((string) $segments[count($segments) - 1]['ends_at'], $tz);
        $midnight = CarbonImmutable::parse($b, $tz)->startOfDay();
        if ($endA->lessThanOrEqualTo($midnight)) {
            return null;
        }
        $limit = $endA->addMinutes($margin);
        $nextSegments = $this->schedule->day($employmentId, $b)['segments'];
        if ($nextSegments !== []) {
            $startB = CarbonImmutable::parse((string) $nextSegments[0]['starts_at'], $tz);
            if ($startB->lessThan($limit)) {
                $limit = $endA->addSeconds(intdiv(max(0, $startB->getTimestamp() - $endA->getTimestamp()), 2));
            }
        }

        return $limit;
    }

    /**
     * Franja nocturna: la de la política o la del parámetro legal del país (RN-ASI-12); null si ninguna.
     *
     * @param  array<string, mixed>|null  $policy
     * @return array{0: string, 1: string}|null
     */
    private function nightWindow(string $employmentId, string $date, ?array $policy): ?array
    {
        if (is_string($policy['night_start'] ?? null) && is_string($policy['night_end'] ?? null)) {
            return [(string) $policy['night_start'], (string) $policy['night_end']];
        }
        $row = DB::table('employments as e')->join('legal_entities as l', 'l.id', '=', 'e.legal_entity_id')->where('e.id', $employmentId)->first(['l.country_code']);
        if ($row === null) {
            return null;
        }
        $regime = DB::table('employment_labor_regimes')->where('employment_id', $employmentId);
        EffectiveDated::applyAsOf($regime, $date);
        $code = $regime->value('labor_regime_code');
        $p = $this->legal->at((string) $row->country_code, 'jornada_nocturna_franja', $date, $code === null ? null : (string) $code);

        return self::parseWindow($p['value'] ?? null);
    }

    /**
     * Acepta «22:00-06:00», ["22:00","06:00"] o {"from":"22:00","to":"06:00"}.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parseWindow(mixed $value): ?array
    {
        if (is_string($value) && preg_match('/^\s*(\d{1,2}:\d{2})\s*[-–a]\s*(\d{1,2}:\d{2})\s*$/u', $value, $m) === 1) {
            return [$m[1], $m[2]];
        }
        if (is_array($value)) {
            $from = $value['from'] ?? $value[0] ?? null;
            $to = $value['to'] ?? $value[1] ?? null;
            if (is_string($from) && is_string($to)) {
                return [$from, $to];
            }
        }

        return null;
    }

    /**
     * Una incidencia por fecha y tipo: el recálculo actualiza sus minutos; las que ya no corresponden y siguen
     * abiertas se descartan (las justificadas se conservan).
     *
     * @param  list<array{kind: string, minutes: int|null}>  $incidents
     */
    private function syncIncidents(AttendanceDay $day, array $incidents): void
    {
        $date = $this->dateOf($day);
        $existing = AttendanceIncident::query()->where('employment_id', $day->employment_id)->where('work_date', $date)->get()->keyBy('kind');
        $wanted = [];
        foreach ($incidents as $i) {
            $wanted[$i['kind']] = true;
            $row = $existing->get($i['kind']);
            if ($row instanceof AttendanceIncident) {
                $row->fill(['minutes' => $i['minutes'], 'attendance_day_id' => $day->id]);
                if ($row->status === 'dismissed' && $row->resolved_by_user_id === null) {
                    $row->status = 'open';
                    $row->justification = null;
                }
                $row->save();

                continue;
            }
            AttendanceIncident::query()->create(['employment_id' => $day->employment_id, 'attendance_day_id' => $day->id, 'work_date' => $date,
                'kind' => $i['kind'], 'minutes' => $i['minutes'], 'status' => 'open']);
        }
        foreach ($existing as $kind => $row) {
            if (! isset($wanted[$kind]) && $row->status === 'open') {
                $row->fill(['status' => 'dismissed', 'justification' => 'recalculated', 'resolved_at' => now()])->save();
            }
        }
    }

    public function dateOf(AttendanceDay $day): string
    {
        return substr((string) $day->work_date, 0, 10);
    }
}
