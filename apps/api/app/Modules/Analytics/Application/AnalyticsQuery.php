<?php

namespace App\Modules\Analytics\Application;

use App\Shared\Permissions\DataScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ANA-3 · ANA-4 · Periodo, filtros y alcance de una consulta analítica.
 *  - Periodo por meses (from, to en AAAA-MM); el último mes llega hasta hoy.
 *  - Filtros combinables: empresa, sede, unidad (con sus descendientes), puesto y jefe (con sus subordinados indirectos,
 *    según la línea de mando de cada foto del periodo).
 *  - Alcance del usuario (RN-ANA-01): las personas de su alcance al inicio o al cierre del periodo (así cuentan quienes
 *    salieron o ingresaron en el periodo); los hechos sin persona (accidentes, vacantes) por las empresas de su alcance.
 */
final class AnalyticsQuery
{
    public const FILTERS = ['legal_entity_id', 'site_id', 'org_unit_id', 'job_profile_id', 'manager_employment_id'];

    public const GROUPS = ['legal_entity', 'site', 'org_unit', 'job_profile'];

    /**
     * @param  array<string, string>  $filters
     */
    private function __construct(
        public readonly string $userId,
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        public readonly array $filters,
        public readonly ?string $groupBy,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public static function from(string $userId, array $input): self
    {
        $errors = [];
        $today = LocalDate::today();
        $from = self::month($input['from'] ?? null, 'from', $errors) ?? $today->startOfMonth()->subMonthsNoOverflow(11);
        $to = self::month($input['to'] ?? null, 'to', $errors) ?? $today->startOfMonth();
        if ($to->greaterThan($today->startOfMonth())) {
            $errors['to'][] = (string) trans('analytics.errors.future_period');
        }
        if ($from->greaterThan($to)) {
            $errors['from'][] = (string) trans('analytics.errors.range');
        } elseif ($from->diffInMonths($to) > 35) {
            $errors['from'][] = (string) trans('analytics.errors.range_too_long');
        }
        $filters = [];
        $raw = $input['filters'] ?? $input;
        foreach (self::FILTERS as $key) {
            $value = is_array($raw) ? ($raw[$key] ?? null) : null;
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_string($value) || preg_match('/^[0-9a-f-]{36}$/i', $value) !== 1) {
                $errors[$key][] = (string) trans('analytics.errors.filter_invalid');

                continue;
            }
            $filters[$key] = $value;
        }
        $group = $input['group_by'] ?? null;
        if ($group !== null && $group !== '' && ! in_array($group, self::GROUPS, true)) {
            $errors['group_by'][] = (string) trans('analytics.errors.group_invalid');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $end = $to->endOfMonth()->min($today);

        return new self($userId, $from->startOfMonth(), $end, $filters, is_string($group) && $group !== '' ? $group : null);
    }

    /** El mismo filtro sobre el periodo inmediatamente anterior de igual duración. */
    public function previous(): self
    {
        $months = (int) $this->start->diffInMonths($this->end->startOfMonth()) + 1;
        $start = $this->start->subMonthsNoOverflow($months);

        return new self($this->userId, $start, $start->addMonthsNoOverflow($months - 1)->endOfMonth(), $this->filters, $this->groupBy);
    }

    /** Un mes del periodo (para la tendencia). */
    public function forMonth(CarbonImmutable $month): self
    {
        return new self($this->userId, $month->startOfMonth(), $month->endOfMonth()->min(LocalDate::today()), $this->filters, $this->groupBy);
    }

    public function withGroup(?string $group): self
    {
        return new self($this->userId, $this->start, $this->end, $this->filters, $group);
    }

    /**
     * @return array<int, CarbonImmutable>
     */
    public function months(): array
    {
        $out = [];
        for ($m = $this->start; $m->lessThanOrEqualTo($this->end); $m = $m->addMonthNoOverflow()) {
            $out[] = $m;
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    public function label(): array
    {
        return ['from' => $this->start->format('Y-m'), 'to' => $this->end->format('Y-m'), 'starts_on' => $this->start->toDateString(), 'ends_on' => $this->end->toDateString()];
    }

    /**
     * Condición SQL sobre un hecho (alias f): alcance del usuario y filtros.
     *
     * @return array{0: string, 1: array<int, mixed>}
     */
    public function where(string $permission = 'analytics.metrics.view'): array
    {
        $parts = [];
        $bindings = [];
        $scope = app(DataScope::class);
        $atEnd = $scope->employmentScope($this->userId, $permission, $this->end->toDateString());
        if ($atEnd !== null) {
            $atStart = $scope->employmentScope($this->userId, $permission, $this->start->toDateString()) ?? $atEnd;
            $entities = $scope->legalEntityIds($this->userId, $permission) ?? [];
            $entitySql = $entities === [] ? 'false' : 'f.legal_entity_id IN ('.implode(',', array_fill(0, count($entities), '?')).')';
            $parts[] = "((f.employment_id IS NOT NULL AND (f.employment_id IN ({$atEnd[0]}) OR f.employment_id IN ({$atStart[0]}))) OR (f.employment_id IS NULL AND {$entitySql}))";
            array_push($bindings, ...$atEnd[1], ...$atStart[1], ...$entities);
        }
        foreach (['legal_entity_id', 'site_id', 'job_profile_id'] as $key) {
            if (isset($this->filters[$key])) {
                $parts[] = "f.{$key} = ?";
                $bindings[] = $this->filters[$key];
            }
        }
        if (isset($this->filters['org_unit_id'])) {
            $parts[] = 'f.org_unit_id IN (WITH RECURSIVE tree AS (SELECT id FROM org_units WHERE id = ? UNION SELECT c.id FROM org_units c JOIN tree t ON c.parent_id = t.id) SELECT id FROM tree)';
            $bindings[] = $this->filters['org_unit_id'];
        }
        if (isset($this->filters['manager_employment_id'])) {
            // Subordinados directos e indirectos en cada foto del periodo (y la del cierre del mes anterior).
            $parts[] = 'f.employment_id IN (WITH RECURSIVE sub AS ('
                .'SELECT h.employment_id, h.snapshot_date FROM analytics_headcount_facts h WHERE h.manager_employment_id = ? AND h.snapshot_date BETWEEN ?::date AND ?::date '
                .'UNION SELECT h.employment_id, h.snapshot_date FROM analytics_headcount_facts h JOIN sub ON h.manager_employment_id = sub.employment_id AND h.snapshot_date = sub.snapshot_date'
                .') SELECT employment_id FROM sub)';
            array_push($bindings, $this->filters['manager_employment_id'], $this->start->subMonthNoOverflow()->startOfMonth()->toDateString(), $this->end->toDateString());
        }

        return [$parts === [] ? 'true' : implode(' AND ', $parts), $bindings];
    }

    /**
     * Fecha de la foto de cierre de cada mes del periodo (la última foto cargada de ese mes), con la del mes anterior
     * al inicio cuando `$withOpening` (dotación promedio).
     *
     * @return array<string, string> mes AAAA-MM => fecha de la foto
     */
    public function closes(bool $withOpening = false): array
    {
        $from = $withOpening ? $this->start->subMonthNoOverflow() : $this->start;

        /** @var array<string, string> */
        return DB::table('analytics_headcount_facts')
            ->whereBetween('snapshot_date', [$from->toDateString(), $this->end->toDateString()])
            ->selectRaw("to_char(snapshot_date, 'YYYY-MM') AS month, max(snapshot_date)::text AS snap")
            ->groupByRaw("to_char(snapshot_date, 'YYYY-MM')")->orderBy('month')
            ->pluck('snap', 'month')->map(fn ($d): string => (string) $d)->all();
    }

    /**
     * @param  array<string, array<int, string>>  $errors
     */
    private static function month(mixed $value, string $field, array &$errors): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $value, $m) !== 1) {
            $errors[$field][] = (string) trans('analytics.errors.month_invalid');

            return null;
        }

        return CarbonImmutable::create((int) $m[1], (int) $m[2], 1) ?: null;
    }
}
