<?php

namespace App\Modules\Scheduling\Application;

use App\Modules\Scheduling\Domain\ShiftAssignmentStateMachine;
use App\Modules\Scheduling\Domain\WorkTimes;
use App\Modules\Scheduling\Infrastructure\Models\Shift;
use App\Modules\Scheduling\Infrastructure\Models\ShiftAssignment;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Time\ApprovedAbsences;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * TUR-4 · TUR-5 · TUR-6 · Planificación de turnos.
 *  - Lo planificado queda en borrador (planned) hasta publicar; solo lo publicado rige y se avisa (RN-TUR-04).
 *  - Validaciones de cada fecha planificada:
 *      RN-TUR-03 ausencia o vacaciones aprobadas → no se asigna (bloquea siempre);
 *      RN-TUR-01 jornada máxima diaria y semanal, RN-TUR-02 descanso mínimo entre jornadas → advierten o bloquean
 *      según la política (limits_mode); con el parámetro legal «por validar» solo advierten;
 *      RN-TUR-08 feriado de la sede → aviso (se trabajará como feriado).
 *  - La asignación masiva y los patrones informan personas, días y conflictos antes de confirmar (TUR-5).
 *  - Cambiar o cancelar un turno publicado lo deja con autor, historial (auditoría) y aviso al afectado (RN-TUR-05).
 */
final class ShiftPlanner
{
    public const NOTICE_PUBLISHED = 'shifts.published';

    public const NOTICE_CHANGED = 'shifts.changed';

    /** Máximo de días por consulta o planificación (un trimestre). */
    public const MAX_RANGE_DAYS = 93;

    /** @var array<string, Shift|null> */
    private array $shifts = [];

    public function __construct(
        private readonly ShiftAssignmentStateMachine $machine,
        private readonly SchedulingFacts $facts,
        private readonly TimePolicyCatalog $policies,
        private readonly ApprovedAbsences $absences,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Planifica (o previsualiza) una lista de días. Cada ítem: employment_id, date, shift_id (null = descanso),
     * shift_pattern_id opcional. Los días con un turno ya publicado no se tocan (se cambian uno por uno).
     *
     * @param  list<array{employment_id: string, date: string, shift_id: string|null, shift_pattern_id?: string|null}>  $items
     * @return array{people: int, days: int, assignments: int, created: int, replaced: int, skipped_published: int, blocked: list<array<string, mixed>>, warnings: list<array<string, mixed>>, ids: list<string>}
     */
    public function plan(array $items, bool $confirm, string $userId, ?string $notes = null): array
    {
        $byEmployment = [];
        foreach ($items as $item) {
            $byEmployment[$item['employment_id']][$item['date']] = $item;
        }
        $result = ['people' => count($byEmployment), 'days' => count(array_unique(array_column($items, 'date'))), 'assignments' => count($items),
            'created' => 0, 'replaced' => 0, 'skipped_published' => 0, 'blocked' => [], 'warnings' => [], 'ids' => []];
        $writes = [];
        foreach ($byEmployment as $employmentId => $days) {
            ksort($days);
            $dates = array_keys($days);
            $series = $this->series($employmentId, (string) reset($dates), (string) end($dates));
            $existing = $this->existing($employmentId, $dates);
            foreach ($days as $date => $item) {
                $current = $existing->get($date);
                if ($current !== null && ShiftAssignmentStateMachine::inForce($current->status)) {
                    $result['skipped_published']++;

                    continue;
                }
                $check = $this->check($employmentId, (string) $date, $item['shift_id'], $series);
                foreach ($check['errors'] as $e) {
                    $result['blocked'][] = $e;
                }
                foreach ($check['warnings'] as $w) {
                    $result['warnings'][] = $w;
                }
                if ($check['errors'] !== []) {
                    continue;
                }
                $series[$date] = $this->entry($item['shift_id'], (string) $date);
                $writes[] = [$item, $current];
                $current === null || $current->status === 'cancelled' ? $result['created']++ : $result['replaced']++;
            }
        }
        $result['warnings'] = self::uniqueIssues($result['warnings']);
        if (! $confirm) {
            return $result;
        }

        DB::transaction(function () use ($writes, $userId, $notes, &$result): void {
            foreach ($writes as [$item, $current]) {
                $result['ids'][] = $this->write($item, $current, $userId, $notes);
            }
        });

        return $result;
    }

    /**
     * Cambia un turno: en borrador se edita; publicado queda «changed» con aviso y auditoría (RN-TUR-05).
     *
     * @return array{assignment: ShiftAssignment, warnings: list<array<string, mixed>>}
     */
    public function change(ShiftAssignment $assignment, ?string $shiftId, ?string $notes, ?string $reason, string $userId): array
    {
        $date = $assignment->work_date;
        if (! ShiftAssignmentStateMachine::inForce($assignment->status) && $assignment->status !== 'planned') {
            throw new InvalidTransitionException($assignment->status, $this->machine->allowedActions($assignment->status));
        }
        $series = $this->series($assignment->employment_id, $date, $date);
        $check = $this->check($assignment->employment_id, $date, $shiftId, $series);
        if ($check['errors'] !== []) {
            throw self::blocked($check['errors']);
        }

        $updated = DB::transaction(function () use ($assignment, $shiftId, $notes, $reason, $userId): ShiftAssignment {
            /** @var ShiftAssignment $locked */
            $locked = ShiftAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditable($locked);
            $published = ShiftAssignmentStateMachine::inForce($locked->status);
            $locked->fill(['shift_id' => $shiftId, 'is_rest_day' => $shiftId === null, 'assigned_by_user_id' => $userId] + ($notes === null ? [] : ['notes' => $notes]));
            if ($published) {
                $locked->status = $this->machine->getNextState($locked->status, ShiftAssignmentStateMachine::CHANGE);
                $locked->changed_at = now();
            }
            $locked->save();
            $this->audit->record($published ? 'shift_assignment.changed' : 'shift_assignment.updated', 'shift_assignment', $locked->id, $before, $this->auditable($locked), $reason);
            if ($published) {
                $this->changed($locked, $reason);
            }

            return $locked;
        });

        return ['assignment' => $updated, 'warnings' => $check['warnings']];
    }

    /** Retira un turno. Si estaba publicado, avisa al trabajador. */
    public function cancel(ShiftAssignment $assignment, ?string $reason): ShiftAssignment
    {
        $this->machine->getNextState($assignment->status, ShiftAssignmentStateMachine::CANCEL);

        return DB::transaction(function () use ($assignment, $reason): ShiftAssignment {
            /** @var ShiftAssignment $locked */
            $locked = ShiftAssignment::query()->whereKey($assignment->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditable($locked);
            $published = ShiftAssignmentStateMachine::inForce($locked->status);
            $locked->status = $this->machine->getNextState($locked->status, ShiftAssignmentStateMachine::CANCEL);
            if ($published) {
                $locked->changed_at = now();
            }
            $locked->save();
            $this->audit->record('shift_assignment.cancelled', 'shift_assignment', $locked->id, $before, $this->auditable($locked), $reason);
            if ($published) {
                $this->changed($locked, $reason);
            }

            return $locked;
        });
    }

    /**
     * Publica los borradores indicados: rigen desde ese momento y cada trabajador recibe un aviso con su periodo.
     *
     * @param  Collection<int, ShiftAssignment>  $drafts
     * @return array{published: int, people: int}
     */
    public function publish(Collection $drafts, string $userId): array
    {
        $count = 0;
        $people = [];
        DB::transaction(function () use ($drafts, $userId, &$count, &$people): void {
            foreach ($drafts as $draft) {
                /** @var ShiftAssignment|null $locked */
                $locked = ShiftAssignment::query()->whereKey($draft->id)->lockForUpdate()->first();
                if ($locked === null || $locked->status !== 'planned') {
                    continue;
                }
                $locked->status = $this->machine->getNextState($locked->status, ShiftAssignmentStateMachine::PUBLISH);
                $locked->published_at = now();
                $locked->published_by_user_id = $userId;
                $locked->save();
                $people[$locked->employment_id][] = $locked->work_date;
                $count++;
            }
            foreach ($people as $employmentId => $dates) {
                sort($dates);
                $from = $dates[0];
                $to = $dates[count($dates) - 1];
                $this->outbox->record(DomainEventTypes::SHIFTS_PUBLISHED, 'employment', (string) $employmentId, [
                    'employment_id' => (string) $employmentId, 'from' => $from, 'to' => $to, 'days' => count($dates),
                ]);
                $this->audit->record('shift_assignment.published', 'employment', (string) $employmentId, null, ['from' => $from, 'to' => $to, 'days' => count($dates)]);
                $this->notifier->notify(self::NOTICE_PUBLISHED, $this->facts->usersOfEmployment((string) $employmentId),
                    ['from' => $from, 'to' => $to, 'days' => count($dates)], 'employment', (string) $employmentId);
            }
        });

        return ['published' => $count, 'people' => count($people)];
    }

    /**
     * Vista del planificador: por persona, sus días con el turno, ausencias, feriados y alertas; horas planificadas
     * frente a su jornada; y la cobertura por día frente al mínimo de la política de la unidad (RN-TUR-06).
     *
     * @param  list<string>  $employmentIds
     * @return array{rows: list<array<string, mixed>>, coverage: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    public function board(array $employmentIds, string $from, string $to, ?string $orgUnitId, ScheduleResolver $resolver): array
    {
        $dates = self::dates($from, $to);
        $rows = [];
        $pending = [];
        $perDay = array_fill_keys($dates, 0);
        foreach ($employmentIds as $employmentId) {
            $facts = $this->facts->employment($employmentId, $from);
            if ($facts === null) {
                continue;
            }
            $series = $this->series($employmentId, $from, $to);
            $existing = ShiftAssignment::query()->where('employment_id', $employmentId)->whereBetween('work_date', [$from, $to])
                ->where('status', '<>', 'cancelled')->get()->keyBy(fn (ShiftAssignment $a) => $a->work_date);
            $limits = $this->limits($employmentId, $from);
            foreach ($limits['pending'] as $code) {
                $pending[$code] = true;
            }
            $days = [];
            $planned = $expected = 0;
            foreach ($dates as $date) {
                $assignment = $existing->get($date);
                $issues = $this->limitIssues($employmentId, $date, $series, $limits);
                $absent = $this->absent($employmentId, $date);
                if ($absent !== null && $assignment !== null && ! $assignment->is_rest_day) {
                    $issues[] = self::issue('absence_conflict', $employmentId, $date, (string) trans('scheduling.absence_conflict_'.$absent));
                }
                $holiday = $this->facts->holiday($facts['site_id'], $date);
                $planned += $series[$date]['minutes'] ?? 0;
                $expected += $resolver->expectedFromSchedule($employmentId, $date);
                if ($assignment !== null && ! $assignment->is_rest_day) {
                    $perDay[$date]++;
                }
                $days[] = [
                    'date' => $date,
                    'assignment' => $assignment === null ? null : $this->present($assignment),
                    'absence' => $absent,
                    'holiday' => $holiday['name'] ?? null,
                    'issues' => $issues,
                ];
            }
            $rows[] = [
                'employment_id' => $employmentId,
                'person_name' => $facts['person_name'],
                'employee_code' => $facts['employee_code'],
                'site_id' => $facts['site_id'],
                'org_unit_id' => $facts['org_unit_id'],
                'planned_minutes' => $planned,
                'expected_minutes' => $expected,
                'days' => $days,
            ];
        }
        $policy = $orgUnitId === null ? null : $this->policies->forUnit($orgUnitId, $from);
        $min = $policy?->min_coverage;
        $coverage = array_map(fn (string $d): array => ['date' => $d, 'scheduled' => $perDay[$d], 'min_coverage' => $min, 'below' => $min !== null && $perDay[$d] < $min], $dates);
        $warnings = [];
        foreach (array_keys($pending) as $code) {
            $warnings[] = ['code' => 'legal_pending_validation', 'message' => (string) trans('scheduling.legal_pending', ['code' => $code])];
        }
        foreach ($coverage as $c) {
            if ($c['below']) {
                $warnings[] = ['code' => 'coverage_below_minimum', 'date' => $c['date'], 'message' => (string) trans('scheduling.coverage_below', ['date' => $c['date'], 'count' => $c['scheduled'], 'min' => $c['min_coverage']])];
            }
        }

        return ['rows' => $rows, 'coverage' => $coverage, 'warnings' => $warnings];
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ShiftAssignment $a): array
    {
        $shift = $a->shift_id === null ? null : $this->shift($a->shift_id);
        $segments = $shift === null ? [] : ShiftCatalog::segments($shift, $a->work_date);

        return [
            'id' => $a->id,
            'employment_id' => $a->employment_id,
            'date' => $a->work_date,
            'shift_id' => $a->shift_id,
            'shift_name' => $shift?->name,
            'shift_code' => $shift?->code,
            'color' => $shift?->color,
            'start_time' => WorkTimes::hm($shift?->start_time),
            'end_time' => WorkTimes::hm($shift?->end_time),
            'segments' => array_map(fn ($s) => ['starts_at' => $s['starts_at'], 'ends_at' => $s['ends_at']], $segments),
            'minutes' => $shift === null ? 0 : WorkTimes::minutes($segments, $shift->break_minutes),
            'is_rest_day' => $a->is_rest_day,
            'site_id' => $a->site_id,
            'shift_pattern_id' => $a->shift_pattern_id,
            'status' => $a->status,
            'notes' => $a->notes,
            'published_at' => $a->published_at?->toIso8601String(),
            'changed_at' => $a->changed_at?->toIso8601String(),
            'allowed_actions' => $this->machine->allowedActions($a->status),
            'created_at' => $a->created_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Validaciones de un día candidato (sin escribir).
     *
     * @param  array<string, array{segments: list<array{starts_at: string, ends_at: string, minutes: int}>, minutes: int}>  $series
     * @return array{errors: list<array<string, mixed>>, warnings: list<array<string, mixed>>}
     */
    public function check(string $employmentId, string $date, ?string $shiftId, array $series): array
    {
        $errors = $warnings = [];
        $facts = $this->facts->employment($employmentId, $date);
        if ($facts === null || in_array($facts['status'], ['cancelled', 'terminated'], true)) {
            return ['errors' => [self::issue('employment_not_active', $employmentId, $date, (string) trans('scheduling.employment_not_active'))], 'warnings' => []];
        }
        if ($shiftId !== null) {
            $shift = $this->shift($shiftId);
            if ($shift === null || $shift->status !== 'active') {
                return ['errors' => [self::issue('shift_not_active', $employmentId, $date, (string) trans('scheduling.shift_not_active'))], 'warnings' => []];
            }
            if (($absent = $this->absent($employmentId, $date)) !== null) {
                $errors[] = self::issue('absence_conflict', $employmentId, $date, (string) trans('scheduling.absence_conflict_'.$absent));
            }
            if (($holiday = $this->facts->holiday($facts['site_id'], $date)) !== null) {
                $warnings[] = self::issue('holiday', $employmentId, $date, (string) trans('scheduling.holiday_worked', ['name' => $holiday['name']]));
            }
        }
        $series[$date] = $this->entry($shiftId, $date);
        $limits = $this->limits($employmentId, $date);
        foreach ($this->limitIssues($employmentId, $date, $series, $limits) as $issue) {
            $limits['mode'] === 'block' ? $errors[] = $issue : $warnings[] = $issue;
        }
        foreach ($limits['pending'] as $code) {
            $warnings[] = ['code' => 'legal_pending_validation', 'message' => (string) trans('scheduling.legal_pending', ['code' => $code])];
        }

        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Días ya planificados (borrador o publicados) de la persona alrededor del rango, con sus tramos.
     *
     * @return array<string, array{segments: list<array{starts_at: string, ends_at: string, minutes: int}>, minutes: int}>
     */
    public function series(string $employmentId, string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from)->subDays(7)->toDateString();
        $end = CarbonImmutable::parse($to)->addDays(7)->toDateString();
        $out = [];
        $rows = ShiftAssignment::query()->where('employment_id', $employmentId)->whereBetween('work_date', [$start, $end])
            ->where('status', '<>', 'cancelled')->get(['work_date', 'shift_id']);
        foreach ($rows as $r) {
            $out[$r->work_date] = $this->entry($r->shift_id, $r->work_date);
        }

        return $out;
    }

    /**
     * Ausencia o vacaciones aprobadas en la fecha (RN-TUR-03): el tipo, o null.
     */
    public function absent(string $employmentId, string $date): ?string
    {
        foreach ($this->absences->on($employmentId, $date) as $absence) {
            if ($absence['unit'] !== 'hours') {
                return 'absence';
            }
        }
        $vacation = DB::table('vacation_requests')->where('employment_id', $employmentId)->whereNull('deleted_at')->whereIn('kind', ['leave', 'advance'])
            ->whereIn('status', ['approved', 'in_progress', 'taken'])->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->exists();

        return $vacation ? 'vacation' : null;
    }

    public function shift(string $id): ?Shift
    {
        if (! array_key_exists($id, $this->shifts)) {
            /** @var Shift|null $s */
            $s = Shift::query()->withTrashed()->whereKey($id)->first();
            $this->shifts[$id] = $s;
        }

        return $this->shifts[$id];
    }

    /**
     * @return list<string>
     */
    public static function dates(string $from, string $to): array
    {
        $out = [];
        for ($d = CarbonImmutable::parse($from); $d->toDateString() <= $to; $d = $d->addDay()) {
            $out[] = $d->toDateString();
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     */
    public static function blocked(array $issues): AyniException
    {
        $first = $issues[0];

        return new AyniException('business_rule_violated', 422, (string) $first['message'],
            array_map(fn (array $i) => ['field' => 'shift_id', 'rule' => (string) $i['code'], 'message' => (string) $i['message']], $issues),
            ['rule' => self::RULES[$first['code']] ?? 'RN-TUR', 'issues' => $issues]);
    }

    private const RULES = ['absence_conflict' => 'RN-TUR-03', 'daily_max' => 'RN-TUR-01', 'weekly_max' => 'RN-TUR-01', 'min_rest' => 'RN-TUR-02'];

    /**
     * @return array{segments: list<array{starts_at: string, ends_at: string, minutes: int}>, minutes: int}
     */
    private function entry(?string $shiftId, string $date): array
    {
        $shift = $shiftId === null ? null : $this->shift($shiftId);
        if ($shift === null) {
            return ['segments' => [], 'minutes' => 0];
        }
        $segments = ShiftCatalog::segments($shift, $date);

        return ['segments' => $segments, 'minutes' => WorkTimes::minutes($segments, $shift->break_minutes)];
    }

    /**
     * Límites aplicables a la persona en la fecha: legales en minutos y el modo de la política.
     *
     * @return array{daily: int|null, weekly: int|null, rest: int|null, mode: string, pending: list<string>}
     */
    private function limits(string $employmentId, string $date): array
    {
        $facts = $this->facts->employment($employmentId, $date);
        $country = $facts['country'] ?? $this->facts->tenantCountry();
        $regime = $facts['regime'] ?? null;
        $out = ['daily' => null, 'weekly' => null, 'rest' => null, 'mode' => 'warn', 'pending' => []];
        foreach (['daily' => SchedulingFacts::DAILY_MAX, 'weekly' => SchedulingFacts::WEEKLY_MAX, 'rest' => SchedulingFacts::MIN_REST] as $key => $code) {
            $l = $this->facts->legalMinutes($country, $code, $date, $regime);
            if ($l['pending_validation']) {
                $out['pending'][] = $code;
            } else {
                $out[$key] = $l['minutes'];
            }
        }
        $policy = $this->policies->resolve($employmentId, $date)['policy'];
        $out['mode'] = $policy === null ? 'warn' : $policy->limits_mode;

        return $out;
    }

    /**
     * @param  array<string, array{segments: list<array{starts_at: string, ends_at: string, minutes: int}>, minutes: int}>  $series
     * @param  array{daily: int|null, weekly: int|null, rest: int|null, mode: string, pending: list<string>}  $limits
     * @return list<array<string, mixed>>
     */
    private function limitIssues(string $employmentId, string $date, array $series, array $limits): array
    {
        $issues = [];
        $day = $series[$date] ?? ['segments' => [], 'minutes' => 0];
        if ($day['segments'] === []) {
            return [];
        }
        if ($limits['daily'] !== null && $day['minutes'] > $limits['daily']) {
            $issues[] = self::issue('daily_max', $employmentId, $date, (string) trans('scheduling.over_daily', ['hours' => intdiv($limits['daily'], 60)]));
        }
        if ($limits['weekly'] !== null) {
            $monday = CarbonImmutable::parse($date)->startOfWeek();
            $total = 0;
            for ($i = 0; $i < 7; $i++) {
                $total += $series[$monday->addDays($i)->toDateString()]['minutes'] ?? 0;
            }
            if ($total > $limits['weekly']) {
                $issues[] = self::issue('weekly_max', $employmentId, $date, (string) trans('scheduling.over_weekly', ['hours' => intdiv($limits['weekly'], 60)]));
            }
        }
        if ($limits['rest'] !== null) {
            $d = CarbonImmutable::parse($date);
            foreach ([[$d->subDay()->toDateString(), $date], [$date, $d->addDay()->toDateString()]] as [$a, $b]) {
                $rest = WorkTimes::restBetween($series[$a]['segments'] ?? [], $series[$b]['segments'] ?? []);
                if ($rest !== null && $rest < $limits['rest']) {
                    $issues[] = self::issue('min_rest', $employmentId, $date, (string) trans('scheduling.min_rest', ['hours' => intdiv($limits['rest'], 60), 'from' => $a, 'to' => $b]));
                    break;
                }
            }
        }

        return $issues;
    }

    /**
     * @param  list<string>  $dates
     * @return Collection<string, ShiftAssignment>
     */
    private function existing(string $employmentId, array $dates): Collection
    {
        return ShiftAssignment::query()->where('employment_id', $employmentId)->whereIn('work_date', $dates)->get()
            ->keyBy(fn (ShiftAssignment $a) => $a->work_date);
    }

    /**
     * @param  array{employment_id: string, date: string, shift_id: string|null, shift_pattern_id?: string|null}  $item
     */
    private function write(array $item, ?ShiftAssignment $current, string $userId, ?string $notes): string
    {
        $site = $this->facts->employment($item['employment_id'], $item['date'])['site_id'] ?? null;
        $values = ['shift_id' => $item['shift_id'], 'is_rest_day' => $item['shift_id'] === null, 'site_id' => $site,
            'shift_pattern_id' => $item['shift_pattern_id'] ?? null, 'assigned_by_user_id' => $userId] + ($notes === null ? [] : ['notes' => $notes]);
        if ($current === null) {
            $a = ShiftAssignment::query()->create($values + ['employment_id' => $item['employment_id'], 'work_date' => $item['date'], 'status' => 'planned'])->refresh();
            $this->audit->record('shift_assignment.planned', 'shift_assignment', $a->id, null, $this->auditable($a));

            return $a->id;
        }
        /** @var ShiftAssignment $locked */
        $locked = ShiftAssignment::query()->whereKey($current->id)->lockForUpdate()->firstOrFail();
        $before = $this->auditable($locked);
        if ($locked->status === 'cancelled') {
            $locked->status = $this->machine->getNextState('cancelled', ShiftAssignmentStateMachine::REPLAN);
        }
        $locked->fill($values)->save();
        $this->audit->record('shift_assignment.planned', 'shift_assignment', $locked->id, $before, $this->auditable($locked));

        return $locked->id;
    }

    private function changed(ShiftAssignment $a, ?string $reason): void
    {
        $shift = $a->shift_id === null ? null : $this->shift($a->shift_id);
        $label = match (true) {
            $a->status === 'cancelled' => (string) trans('scheduling.shift_cancelled_label'),
            $shift === null => (string) trans('scheduling.rest_day_label'),
            default => $shift->name,
        };
        $this->outbox->record(DomainEventTypes::SHIFT_CHANGED, 'shift_assignment', $a->id, [
            'shift_assignment_id' => $a->id, 'employment_id' => $a->employment_id, 'date' => $a->work_date, 'status' => $a->status, 'shift_id' => $a->shift_id,
        ]);
        $this->notifier->notify(self::NOTICE_CHANGED, $this->facts->usersOfEmployment($a->employment_id),
            ['date' => $a->work_date, 'shift' => $label, 'reason' => $reason ?? ''], 'shift_assignment', $a->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(ShiftAssignment $a): array
    {
        return ['employment_id' => $a->employment_id, 'date' => $a->work_date, 'shift_id' => $a->shift_id, 'is_rest_day' => $a->is_rest_day, 'status' => $a->status];
    }

    /**
     * @return array{code: string, employment_id: string, date: string, message: string}
     */
    private static function issue(string $code, string $employmentId, string $date, string $message): array
    {
        return ['code' => $code, 'employment_id' => $employmentId, 'date' => $date, 'message' => $message];
    }

    /**
     * @param  list<array<string, mixed>>  $issues
     * @return list<array<string, mixed>>
     */
    private static function uniqueIssues(array $issues): array
    {
        $seen = [];
        $out = [];
        foreach ($issues as $i) {
            $key = $i['code'].'|'.($i['employment_id'] ?? '').'|'.($i['date'] ?? '');
            if ($i['code'] === 'legal_pending_validation') {
                $key = 'pending|'.$i['message'];
            }
            if (! isset($seen[$key]) && count($out) < 200) {
                $seen[$key] = true;
                $out[] = $i;
            }
        }

        return $out;
    }
}
