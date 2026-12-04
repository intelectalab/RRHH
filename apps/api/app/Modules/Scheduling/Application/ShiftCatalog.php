<?php

namespace App\Modules\Scheduling\Application;

use App\Modules\Scheduling\Domain\CatalogItemStateMachine;
use App\Modules\Scheduling\Domain\WorkTimes;
use App\Modules\Scheduling\Infrastructure\Models\Shift;
use App\Modules\Scheduling\Infrastructure\Models\ShiftPattern;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\InvalidTransitionException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * TUR-3 · Catálogo de turnos (agrupados por sede) y TUR-5 · patrones rotativos (plantillas reutilizables).
 *  - Un turno partido tiene dos tramos el mismo día; uno que cruza la medianoche se imputa al día de inicio.
 *  - Un turno con planificación publicada solo admite cambiar nombre, color y sede: sus horas ya rigen.
 *  - Un patrón es un ciclo de días: cada día es un turno del catálogo o descanso.
 */
final class ShiftCatalog
{
    public const SHIFT_FIELDS = ['code', 'name', 'kind', 'start_time', 'end_time', 'second_start_time', 'second_end_time', 'break_minutes', 'color', 'site_id', 'generates_night_hours'];

    public function __construct(
        private readonly CatalogItemStateMachine $machine,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createShift(array $data): Shift
    {
        $values = $this->shiftValues($data);

        return DB::transaction(function () use ($values): Shift {
            $shift = Shift::query()->create($values + ['status' => 'active']);
            $shift->refresh();
            $this->audit->record('shift.created', 'shift', $shift->id, null, $shift->only(self::SHIFT_FIELDS));

            return $shift;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateShift(Shift $shift, array $data): Shift
    {
        $times = array_intersect(array_keys($data), ['kind', 'start_time', 'end_time', 'second_start_time', 'second_end_time', 'break_minutes', 'generates_night_hours']);
        if ($times !== [] && DB::table('shift_assignments')->where('shift_id', $shift->id)->whereIn('status', ['published', 'changed'])->exists()) {
            throw new AyniException('conflict', 409, (string) trans('scheduling.shift_in_use'), [], ['reason' => 'shift_in_use']);
        }
        $values = $this->shiftValues($data + $shift->only(self::SHIFT_FIELDS));

        return DB::transaction(function () use ($shift, $values): Shift {
            $before = $shift->only(self::SHIFT_FIELDS);
            $shift->fill($values)->save();
            $this->audit->record('shift.updated', 'shift', $shift->id, $before, $shift->only(self::SHIFT_FIELDS));

            return $shift;
        });
    }

    public function transition(Model $item, string $type, string $action, ?string $reason): Model
    {
        /** @var Shift|ShiftPattern $item */
        if (! $this->machine->can($item->status, $action)) {
            throw new InvalidTransitionException($item->status, $this->machine->allowedActions($item->status));
        }
        $from = $item->status;
        $item->status = $this->machine->getNextState($item->status, $action);
        if ($item instanceof Shift) {
            $item->archived_at = $item->status === 'archived' ? now() : null;
        }
        $item->save();
        $this->audit->record($type.'.'.$action, $type, $item->id, ['status' => $from], ['status' => $item->status], $reason);

        return $item;
    }

    /**
     * Tramos del turno en una fecha (horas locales); un tramo que cruza la medianoche termina al día siguiente.
     *
     * @return list<array{starts_at: string, ends_at: string, minutes: int}>
     */
    public static function segments(Shift $shift, string $date): array
    {
        $spans = [[(string) $shift->start_time, (string) $shift->end_time]];
        if ($shift->second_start_time !== null && $shift->second_end_time !== null) {
            $spans[] = [(string) $shift->second_start_time, (string) $shift->second_end_time];
        }
        $segments = WorkTimes::segments($date, $spans);
        // El segundo tramo de un partido empieza después del primero el mismo día de inicio.
        if (count($segments) === 2 && $segments[1]['starts_at'] < $segments[0]['ends_at']) {
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.split_overlap'));
        }

        return $segments;
    }

    public static function minutes(Shift $shift): int
    {
        return WorkTimes::minutes(self::segments($shift, '2000-01-03'), $shift->break_minutes);
    }

    /**
     * @return array<string, mixed>
     */
    public function presentShift(Shift $s): array
    {
        return [
            'id' => $s->id,
            'code' => $s->code,
            'name' => $s->name,
            'kind' => $s->kind,
            'site_id' => $s->site_id,
            'site_name' => $s->site_id === null ? null : DB::table('sites')->where('id', $s->site_id)->value('name'),
            'start_time' => WorkTimes::hm($s->start_time),
            'end_time' => WorkTimes::hm($s->end_time),
            'second_start_time' => WorkTimes::hm($s->second_start_time),
            'second_end_time' => WorkTimes::hm($s->second_end_time),
            'crosses_midnight' => $s->crosses_midnight,
            'break_minutes' => $s->break_minutes,
            'duration_minutes' => self::minutes($s),
            'generates_night_hours' => $s->generates_night_hours,
            'color' => $s->color,
            'status' => $s->status,
            'archived_at' => $s->archived_at?->toIso8601String(),
            'allowed_actions' => $this->machine->allowedActions($s->status),
            'created_at' => $s->created_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    // ------------------------------------------------------------------ Patrones (TUR-5)

    /**
     * @param  array<string, mixed>  $data
     */
    public function savePattern(?ShiftPattern $pattern, array $data): ShiftPattern
    {
        $values = array_intersect_key($data, array_flip(['code', 'name']));
        if (array_key_exists('days', $data)) {
            $days = $this->patternDays((array) $data['days']);
            $values['pattern'] = $days;
            $values['cycle_length'] = count($days);
        }

        return DB::transaction(function () use ($pattern, $values): ShiftPattern {
            $before = $pattern?->only(['code', 'name', 'pattern']);
            $pattern ??= new ShiftPattern(['status' => 'active']);
            $pattern->fill($values)->save();
            $pattern->refresh();
            $this->audit->record($before === null ? 'shift_pattern.created' : 'shift_pattern.updated', 'shift_pattern', $pattern->id, $before, $pattern->only(['code', 'name', 'pattern']));

            return $pattern;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function presentPattern(ShiftPattern $p): array
    {
        $ids = array_values(array_filter(array_map(fn ($d) => is_array($d) ? ($d['shift_id'] ?? null) : null, (array) $p->pattern)));
        $shifts = $ids === [] ? collect() : Shift::query()->withTrashed()->whereIn('id', $ids)->get()->keyBy('id');

        return [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'cycle_length' => $p->cycle_length,
            'days' => array_map(function ($d, int $i) use ($shifts): array {
                $id = is_array($d) ? ($d['shift_id'] ?? null) : null;
                $shift = $id === null ? null : $shifts->get($id);

                return ['day' => $i + 1, 'shift_id' => $id, 'shift_name' => $shift?->name, 'color' => $shift?->color, 'is_rest_day' => $id === null];
            }, array_values((array) $p->pattern), array_keys(array_values((array) $p->pattern))),
            'status' => $p->status,
            'allowed_actions' => $this->machine->allowedActions($p->status),
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<int, mixed>  $days
     * @return list<array{shift_id: string|null}>
     */
    private function patternDays(array $days): array
    {
        if ($days === [] || count($days) > 366) {
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.pattern_days'), [['field' => 'days', 'rule' => 'size', 'message' => (string) trans('scheduling.pattern_days')]]);
        }
        $out = [];
        foreach (array_values($days) as $d) {
            $id = is_array($d) ? ($d['shift_id'] ?? null) : $d;
            if ($id !== null && Shift::query()->whereKey($id)->where('status', 'active')->doesntExist()) {
                throw new AyniException('validation_failed', 422, (string) trans('scheduling.shift_not_active'), [['field' => 'days', 'rule' => 'exists', 'message' => (string) trans('scheduling.shift_not_active')]]);
            }
            $out[] = ['shift_id' => $id === null ? null : (string) $id];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function shiftValues(array $data): array
    {
        $values = array_intersect_key($data, array_flip(self::SHIFT_FIELDS));
        $split = ($values['kind'] ?? null) === 'split';
        $hasSecond = ($values['second_start_time'] ?? null) !== null && ($values['second_end_time'] ?? null) !== null;
        if ($split !== $hasSecond) {
            $message = (string) trans($split ? 'scheduling.split_needs_two' : 'scheduling.second_only_split');
            throw new AyniException('validation_failed', 422, $message, [['field' => 'second_start_time', 'rule' => 'split', 'message' => $message]]);
        }
        if (! $hasSecond) {
            $values['second_start_time'] = $values['second_end_time'] = null;
        }
        $values['crosses_midnight'] = WorkTimes::crossesMidnight((string) $values['start_time'], (string) $values['end_time'])
            || ($hasSecond && WorkTimes::crossesMidnight((string) $values['second_start_time'], (string) $values['second_end_time']));
        $probe = new Shift($values + ['break_minutes' => 0]);
        if (self::minutes($probe) <= 0) {
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.day_without_minutes'), [['field' => 'break_minutes', 'rule' => 'scheduling', 'message' => (string) trans('scheduling.day_without_minutes')]]);
        }

        return $values;
    }
}
