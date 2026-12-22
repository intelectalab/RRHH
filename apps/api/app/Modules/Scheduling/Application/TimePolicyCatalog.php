<?php

namespace App\Modules\Scheduling\Application;

use App\Modules\Scheduling\Infrastructure\Models\TimePolicy;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Time\LocalDate;
use App\Shared\Vigencia\EffectiveDated;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * TUR-2 · Políticas de tiempo por organización, empresa, sede o unidad (grupo), con vigencia.
 *  - Una política es la fila vigente de su nivel: cambiarla desde una fecha cierra la vigente el día anterior e
 *    inserta otra (regla 2); una versión que aún no empezó se corrige en el lugar.
 *  - Tolerancia, redondeo, sobretiempo, ventana nocturna, horario por defecto (RN-TUR-07), si los límites
 *    advierten o bloquean (RN-TUR-01, RN-TUR-02) y la cobertura mínima (RN-TUR-06) son de la política, no del código.
 *  - La política de un trabajador en una fecha se resuelve de lo más específico a lo más general:
 *    unidad (y sus unidades padre) → sede → empresa → organización.
 */
final class TimePolicyCatalog
{
    public const FIELDS = ['name', 'tolerance_minutes', 'rounding_minutes', 'overtime_requires_approval', 'overtime_compensation', 'time_bank_expiry_days',
        'night_start', 'night_end', 'min_overtime_minutes', 'allowed_punch_methods', 'require_geofence', 'require_selfie', 'offline_allowed',
        'work_schedule_id', 'limits_mode', 'min_coverage'];

    public const SCOPE = ['legal_entity_id', 'site_id', 'org_unit_id'];

    public function __construct(
        private readonly SchedulingFacts $facts,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Crea la política de un nivel desde una fecha. 409 si el nivel ya tiene una política vigente o futura.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): TimePolicy
    {
        $scope = self::scopeOf($data);
        $from = (string) ($data['effective_from'] ?? LocalDate::string());

        return DB::transaction(function () use ($data, $scope, $from): TimePolicy {
            $existing = $this->scoped($scope)->lockForUpdate()->get();
            if ($existing->contains(fn (TimePolicy $p) => $p->valid_to === null || substr((string) $p->valid_to, 0, 10) >= $from)) {
                throw new AyniException('conflict', 409, (string) trans('scheduling.policy_scope_exists'), [], ['reason' => 'policy_scope_exists']);
            }
            $policy = TimePolicy::query()->create(self::values($data) + $scope + ['valid_from' => $from, 'valid_to' => null])->refresh();
            $this->audit->record('time_policy.created', 'time_policy', $policy->id, null, $this->auditable($policy));

            return $policy;
        });
    }

    /**
     * Cambia la política desde una fecha. Solo el nombre se corrige en la versión vigente; lo demás crea otra
     * versión (o corrige en el lugar la versión que todavía no empezó).
     *
     * @param  array<string, mixed>  $data
     */
    public function change(TimePolicy $policy, array $data): TimePolicy
    {
        $rules = array_diff(array_keys(self::values($data)), ['name']);
        $from = (string) ($data['effective_from'] ?? LocalDate::string());

        return DB::transaction(function () use ($policy, $data, $rules, $from): TimePolicy {
            /** @var TimePolicy $locked */
            $locked = TimePolicy::query()->whereKey($policy->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditable($locked);
            $start = substr((string) $locked->valid_from, 0, 10);
            if ($rules === [] || ($start === $from && $start >= LocalDate::string())) {
                $locked->fill(self::values($data))->save();
                $this->audit->record('time_policy.updated', 'time_policy', $locked->id, $before, $this->auditable($locked));

                return $locked;
            }
            if ($locked->valid_to !== null) {
                throw new AyniException('conflict', 409, (string) trans('scheduling.policy_closed'), [], ['reason' => 'policy_closed']);
            }
            if ($from <= $start) {
                throw new AyniException('overlap', 409, (string) trans('validity.same_day'), [], ['reason' => 'same_day']);
            }
            $locked->valid_to = CarbonImmutable::parse($from)->subDay()->toDateString();
            $locked->save();
            $next = TimePolicy::query()->create(self::values($data) + $locked->only(self::FIELDS) + $locked->only(self::SCOPE) + ['valid_from' => $from, 'valid_to' => null])->refresh();
            $this->audit->record('time_policy.changed', 'time_policy', $next->id, $before, $this->auditable($next));

            return $next;
        });
    }

    /** Archiva la política: deja de regir desde el día siguiente a la fecha indicada (por defecto, hoy). */
    public function archive(TimePolicy $policy, ?string $lastDay, ?string $reason): TimePolicy
    {
        $day = $lastDay ?? LocalDate::string();
        if ($policy->valid_to !== null && substr((string) $policy->valid_to, 0, 10) <= $day) {
            throw new AyniException('invalid_transition', 409, (string) trans('scheduling.policy_closed'), [], ['current_status' => 'archived', 'allowed_actions' => []]);
        }
        if ($day < substr((string) $policy->valid_from, 0, 10)) {
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.policy_archive_before_start'), [['field' => 'effective_to', 'rule' => 'after_or_equal', 'message' => (string) trans('scheduling.policy_archive_before_start')]]);
        }
        $before = $this->auditable($policy);
        $policy->valid_to = $day;
        $policy->save();
        $this->audit->record('time_policy.archived', 'time_policy', $policy->id, $before, $this->auditable($policy), $reason);

        return $policy;
    }

    /**
     * Política aplicable a una relación laboral en una fecha, con el nivel del que viene y la cadena revisada.
     *
     * @return array{policy: TimePolicy|null, level: string|null, chain: list<array{level: string, id: string|null, policy_id: string|null}>}
     */
    public function resolve(string $employmentId, string $date): array
    {
        $e = $this->facts->employment($employmentId, $date);
        if ($e === null) {
            return ['policy' => null, 'level' => null, 'chain' => []];
        }
        $chain = [];
        foreach ($this->unitAncestors($e['org_unit_id']) as $unit) {
            $chain[] = ['org_unit', $unit, ['org_unit_id' => $unit]];
        }
        $chain[] = ['site', $e['site_id'], ['site_id' => $e['site_id']]];
        $chain[] = ['legal_entity', $e['legal_entity_id'], ['legal_entity_id' => $e['legal_entity_id']]];
        $chain[] = ['organization', null, []];
        $seen = [];
        foreach ($chain as [$level, $id, $scope]) {
            if ($level !== 'organization' && $id === null) {
                continue;
            }
            $policy = $this->at($scope, $date);
            $seen[] = ['level' => $level, 'id' => $id, 'policy_id' => $policy?->id];
            if ($policy !== null) {
                return ['policy' => $policy, 'level' => $level, 'chain' => $seen];
            }
        }

        return ['policy' => null, 'level' => null, 'chain' => $seen];
    }

    /** Política de un nivel exacto vigente a la fecha (para la cobertura mínima de una unidad). */
    public function forUnit(?string $orgUnitId, string $date): ?TimePolicy
    {
        foreach ($this->unitAncestors($orgUnitId) as $unit) {
            if (($p = $this->at(['org_unit_id' => $unit], $date)) !== null) {
                return $p;
            }
        }

        return null;
    }

    /**
     * @return list<TimePolicy>
     */
    public function history(TimePolicy $policy): array
    {
        /** @var list<TimePolicy> */
        return array_values($this->scoped($policy->only(self::SCOPE))->orderByDesc('valid_from')->get()->all());
    }

    /**
     * @return array<string, mixed>
     */
    public function present(TimePolicy $p, ?string $level = null): array
    {
        $scopeLevel = $p->org_unit_id !== null ? 'org_unit' : ($p->site_id !== null ? 'site' : ($p->legal_entity_id !== null ? 'legal_entity' : 'organization'));
        $names = [
            'legal_entity_name' => $p->legal_entity_id === null ? null : DB::table('legal_entities')->where('id', $p->legal_entity_id)->value('legal_name'),
            'site_name' => $p->site_id === null ? null : DB::table('sites')->where('id', $p->site_id)->value('name'),
            'org_unit_name' => $p->org_unit_id === null ? null : DB::table('org_units')->where('id', $p->org_unit_id)->value('name'),
            'work_schedule_name' => $p->work_schedule_id === null ? null : DB::table('work_schedules')->where('id', $p->work_schedule_id)->value('name'),
        ];
        $today = LocalDate::string();
        $to = $p->valid_to === null ? null : substr((string) $p->valid_to, 0, 10);

        return [
            'id' => $p->id,
            'name' => $p->name,
            'scope_level' => $scopeLevel,
            'legal_entity_id' => $p->legal_entity_id,
            'site_id' => $p->site_id,
            'org_unit_id' => $p->org_unit_id,
            'tolerance_minutes' => $p->tolerance_minutes,
            'rounding_minutes' => $p->rounding_minutes,
            'overtime_requires_approval' => $p->overtime_requires_approval,
            'overtime_compensation' => $p->overtime_compensation,
            'time_bank_expiry_days' => $p->time_bank_expiry_days,
            'night_start' => $p->night_start === null ? null : substr((string) $p->night_start, 0, 5),
            'night_end' => $p->night_end === null ? null : substr((string) $p->night_end, 0, 5),
            'min_overtime_minutes' => $p->min_overtime_minutes,
            'allowed_punch_methods' => self::punchMethods($p->allowed_punch_methods),
            'require_geofence' => $p->require_geofence,
            'require_selfie' => $p->require_selfie,
            'offline_allowed' => $p->offline_allowed,
            'work_schedule_id' => $p->work_schedule_id,
            'limits_mode' => $p->limits_mode,
            'min_coverage' => $p->min_coverage,
            'valid_from' => substr((string) $p->valid_from, 0, 10),
            'valid_to' => $to,
            'status' => $to !== null && $to < $today ? 'archived' : 'active',
            'resolved_from' => $level,
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ] + $names;
    }

    /**
     * Lo que el puerto ScheduledWork entrega a asistencia.
     *
     * @return array<string, mixed>|null
     */
    public function forAttendance(string $employmentId, string $date): ?array
    {
        $resolved = $this->resolve($employmentId, $date);

        return $resolved['policy'] === null ? null : $this->present($resolved['policy'], $resolved['level']);
    }

    /**
     * @param  array<string, mixed>  $scope
     * @return Builder<TimePolicy>
     */
    private function scoped(array $scope): Builder
    {
        $q = TimePolicy::query();
        foreach (self::SCOPE as $column) {
            ($scope[$column] ?? null) === null ? $q->whereNull($column) : $q->where($column, $scope[$column]);
        }

        return $q;
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    private function at(array $scope, string $date): ?TimePolicy
    {
        $q = $this->scoped($scope);
        EffectiveDated::applyAsOf($q->getQuery(), $date);

        /** @var TimePolicy|null */
        return $q->first();
    }

    /**
     * La unidad y sus unidades padre, de la más cercana a la más lejana.
     *
     * @return list<string>
     */
    private function unitAncestors(?string $unitId): array
    {
        $out = [];
        while ($unitId !== null && ! in_array($unitId, $out, true) && count($out) < 50) {
            $out[] = $unitId;
            $parent = DB::table('org_units')->where('id', $unitId)->value('parent_id');
            $unitId = $parent === null ? null : (string) $parent;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function values(array $data): array
    {
        $values = array_intersect_key($data, array_flip(self::FIELDS));
        if (array_key_exists('allowed_punch_methods', $values)) {
            $values['allowed_punch_methods'] = $values['allowed_punch_methods'] === null ? null : '{'.implode(',', (array) $values['allowed_punch_methods']).'}';
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{legal_entity_id: string|null, site_id: string|null, org_unit_id: string|null}
     */
    private static function scopeOf(array $data): array
    {
        $scope = ['legal_entity_id' => null, 'site_id' => null, 'org_unit_id' => null];
        foreach (self::SCOPE as $c) {
            if (($data[$c] ?? null) !== null) {
                $scope[$c] = (string) $data[$c];
            }
        }
        if (count(array_filter($scope)) > 1) {
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.policy_one_scope'), [['field' => 'scope', 'rule' => 'one_scope', 'message' => (string) trans('scheduling.policy_one_scope')]]);
        }

        return $scope;
    }

    /**
     * @return list<string>|null
     */
    private static function punchMethods(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value, '{}');

        return $text === '' ? [] : explode(',', $text);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(TimePolicy $p): array
    {
        return $p->only(array_merge(self::FIELDS, self::SCOPE)) + ['valid_from' => substr((string) $p->valid_from, 0, 10), 'valid_to' => $p->valid_to === null ? null : substr((string) $p->valid_to, 0, 10)];
    }
}
