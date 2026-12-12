<?php

namespace App\Modules\Analytics\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ANA-2 · Motor de indicadores: una fórmula única por código (la publicada en metric_definitions, RN-ANA-04), siempre
 * sobre la capa analítica y con el alcance y los filtros de la consulta (AnalyticsQuery).
 *
 * RN-ANA-03 · Indicadores sensibles (costo, distribución salarial, diversidad): un segmento con menos personas que el
 * mínimo de confidencialidad (analitica.tamano_minimo_segmento) se agrupa en «otros»; si aun así no llega, se oculta.
 * Cada cálculo de un indicador sensible queda en el registro de accesos (regla 7).
 */
final class MetricEngine
{
    /** Indicadores que solo se muestran agregados (sin listado de personas). */
    public const NO_DRILL_DOWN = ['labor_cost', 'salary_distribution', 'diversity_sex', 'diversity_age', 'sst_accidents'];

    private const SENSITIVE = ['labor_cost' => 'salary', 'salary_distribution' => 'salary', 'diversity_sex' => 'other', 'diversity_age' => 'other'];

    private const EVENT_COUNTS = ['hires' => 'hire', 'terminations' => 'termination', 'promotions' => 'promotion', 'transfers' => 'transfer',
        'late_days' => 'late_day', 'training_completions' => 'training_completion', 'sst_accidents' => 'sst_accident', 'requisitions_filled' => 'requisition_filled'];

    private const EVENT_SUMS = ['absence_days' => 'absence_days', 'overtime_hours' => 'overtime_hours'];

    private const OTHERS = '_others';

    private const ALL = '_all';

    /** @var array<string, bool> */
    private array $logged = [];

    public function __construct(private readonly ParameterResolver $parameters) {}

    public function minimumGroup(): int
    {
        $v = $this->parameters->value('analitica.tamano_minimo_segmento');

        return max(1, is_numeric($v) ? (int) $v : 5);
    }

    /**
     * Valor del indicador para el periodo, total o por segmento (group_by).
     *
     * @return array{value: mixed, population: int|null, suppressed: bool, segments?: array<int, array<string, mixed>>}
     */
    public function compute(string $code, AnalyticsQuery $q): array
    {
        $sensitive = isset(self::SENSITIVE[$code]);
        if ($sensitive) {
            $this->logAccess($code);
        }
        if ($q->groupBy === null) {
            $total = $this->values($code, $q, [])[self::ALL] ?? ['value' => null, 'population' => 0];
            $suppressed = $sensitive && $total['population'] > 0 && $total['population'] < $this->minimumGroup();

            return ['value' => $suppressed ? null : $total['value'], 'population' => $suppressed ? null : $total['population'], 'suppressed' => $suppressed];
        }

        $values = $this->values($code, $q, []);
        if ($sensitive) {
            $min = $this->minimumGroup();
            $small = array_keys(array_filter($values, fn (array $v): bool => $v['population'] > 0 && $v['population'] < $min));
            if ($small !== []) {
                $values = $this->values($code, $q, $small);
            }
        }
        $labels = $this->labels($q->groupBy, array_keys($values));
        $segments = [];
        $min = $this->minimumGroup();
        foreach ($values as $key => $v) {
            $hidden = $sensitive && $v['population'] > 0 && $v['population'] < $min;
            $segments[] = [
                'key' => $key === self::OTHERS || $key === '' ? null : $key,
                'label' => $key === self::OTHERS ? (string) trans('analytics.segment_others') : ($labels[$key] ?? (string) trans('analytics.segment_unassigned')),
                'value' => $hidden ? null : $v['value'],
                'population' => $hidden ? null : $v['population'],
                'suppressed' => $hidden,
            ];
        }
        usort($segments, fn (array $a, array $b): int => strcmp((string) $a['label'], (string) $b['label']));

        return ['value' => null, 'population' => null, 'suppressed' => false, 'segments' => $segments];
    }

    /**
     * Serie mensual del periodo (tendencia).
     *
     * @return array<int, array{month: string, value: mixed}>
     */
    public function series(string $code, AnalyticsQuery $q): array
    {
        $out = [];
        foreach ($q->withGroup(null)->months() as $m) {
            $r = $this->compute($code, $q->withGroup(null)->forMonth($m));
            $out[] = ['month' => $m->format('Y-m'), 'value' => $r['value']];
        }

        return $out;
    }

    /**
     * ANA-3 · Listado que explica el indicador (según permisos: analytics.metrics.drill_down y su alcance).
     *
     * @return array<int, array<string, mixed>>
     */
    public function drillDown(string $code, AnalyticsQuery $q, ?string $segment, int $limit = 500): array
    {
        if (in_array($code, self::NO_DRILL_DOWN, true)) {
            throw new AyniException('drill_down_not_available', 422, (string) trans('analytics.errors.drill_down_not_available'));
        }
        [$where, $bindings] = $q->withGroup(null)->where('analytics.metrics.drill_down');
        if ($q->groupBy !== null && $segment !== null) {
            $where .= ' AND f.'.$q->groupBy.'_id = ?';
            $bindings[] = $segment;
        }
        $person = "concat_ws(' ', p.first_names, p.paternal_surname, p.maternal_surname)";
        $joins = 'LEFT JOIN employments e ON e.id = f.employment_id LEFT JOIN people p ON p.id = e.person_id
            LEFT JOIN legal_entities le ON le.id = f.legal_entity_id LEFT JOIN sites si ON si.id = f.site_id
            LEFT JOIN org_units ou ON ou.id = f.org_unit_id LEFT JOIN job_profiles jp ON jp.id = f.job_profile_id';
        $cols = "f.employment_id, e.employee_code, {$person} AS employee_name, le.legal_name AS legal_entity_name, si.name AS site_name, ou.name AS org_unit_name, jp.name AS job_profile_name";

        if (in_array($code, ['headcount', 'average_headcount', 'avg_tenure_years', 'trainees_headcount'], true)) {
            $close = $this->closeDate($q);
            if ($close === null) {
                return [];
            }
            $kind = $code === 'trainees_headcount' ? "f.employment_kind <> 'employee'" : "f.employment_kind = 'employee'";
            $rows = DB::select("SELECT {$cols}, f.hire_date::text AS hire_date, f.snapshot_date::text AS date FROM analytics_headcount_facts f {$joins}
                WHERE f.snapshot_date = ?::date AND {$kind} AND {$where} ORDER BY employee_name LIMIT {$limit}", [$close, ...$bindings]);

            return array_map(fn (\stdClass $r): array => (array) $r, $rows);
        }

        $kinds = match ($code) {
            'turnover_rate' => ['termination'],
            'internal_mobility_rate' => ['promotion', 'transfer'],
            'absence_days_per_employee' => ['absence_days'],
            'time_to_fill_days' => ['requisition_filled'],
            'open_requisitions' => ['open_requisition'],
            default => [self::EVENT_COUNTS[$code] ?? self::EVENT_SUMS[$code] ?? null],
        };
        if (in_array(null, $kinds, true)) {
            throw new AyniException('not_found', 404);
        }
        $range = 'f.fact_date BETWEEN ?::date AND ?::date';
        $rangeBindings = [$q->start->toDateString(), $q->end->toDateString()];
        if ($code === 'open_requisitions') {
            $close = $this->closeDate($q);
            if ($close === null) {
                return [];
            }
            $range = 'f.fact_date = ?::date';
            $rangeBindings = [$close];
        }
        $in = implode(',', array_fill(0, count($kinds), '?'));
        if (in_array($code, ['open_requisitions', 'requisitions_filled', 'time_to_fill_days'], true)) {
            $rows = DB::select("SELECT jr.id AS job_requisition_id, jr.code, jr.title, jr.opened_at::date::text AS opened_on, jr.closed_at::date::text AS closed_on,
                    le.legal_name AS legal_entity_name, si.name AS site_name, ou.name AS org_unit_name, f.fact_date::text AS date, f.quantity::float AS quantity
                FROM analytics_event_facts f JOIN job_requisitions jr ON jr.id = f.source_id
                LEFT JOIN legal_entities le ON le.id = f.legal_entity_id LEFT JOIN sites si ON si.id = f.site_id LEFT JOIN org_units ou ON ou.id = f.org_unit_id
                WHERE f.kind IN ({$in}) AND {$range} AND {$where} ORDER BY f.fact_date DESC LIMIT {$limit}", [...$kinds, ...$rangeBindings, ...$bindings]);
        } else {
            $rows = DB::select("SELECT {$cols}, f.kind, f.fact_date::text AS date, f.quantity::float AS quantity FROM analytics_event_facts f {$joins}
                WHERE f.kind IN ({$in}) AND {$range} AND {$where} ORDER BY f.fact_date DESC, employee_name LIMIT {$limit}", [...$kinds, ...$rangeBindings, ...$bindings]);
        }

        return array_map(fn (\stdClass $r): array => (array) $r, $rows);
    }

    /** Fecha de la foto de cierre del periodo (la última cargada del último mes). */
    public function closeDate(AnalyticsQuery $q): ?string
    {
        $closes = $q->closes();

        return $closes[$q->end->format('Y-m')] ?? null;
    }

    /**
     * @param  array<int, string>  $merge  segmentos que se agrupan en «otros»
     * @return array<string, array{value: mixed, population: int}>
     */
    private function values(string $code, AnalyticsQuery $q, array $merge): array
    {
        // Sin hechos en el periodo, un conteo o una suma vale cero (no «sin dato»).
        if (isset(self::EVENT_COUNTS[$code])) {
            return $this->zero($q, $this->round($this->events($q, self::EVENT_COUNTS[$code], 'count', $merge), 0));
        }
        if (isset(self::EVENT_SUMS[$code])) {
            return $this->zero($q, $this->round($this->events($q, self::EVENT_SUMS[$code], 'sum', $merge), 2));
        }

        return match ($code) {
            'headcount' => $this->headcountAtClose($q, 'employee', $merge),
            'trainees_headcount' => $this->headcountAtClose($q, 'trainee', $merge),
            'average_headcount' => $this->round($this->averageHeadcount($q, $merge), 2),
            'turnover_rate' => $this->ratio($this->events($q, 'termination', 'count', $merge), $this->averageHeadcount($q, $merge), 100),
            'internal_mobility_rate' => $this->ratio($this->sum($this->events($q, 'promotion', 'count', $merge), $this->events($q, 'transfer', 'count', $merge)), $this->averageHeadcount($q, $merge), 100),
            'absence_days_per_employee' => $this->ratio($this->events($q, 'absence_days', 'sum', $merge), $this->averageHeadcount($q, $merge), 1),
            'avg_tenure_years' => $this->tenure($q, $merge),
            'time_to_fill_days' => $this->round($this->events($q, 'requisition_filled', 'avg', $merge), 1),
            'open_requisitions' => $this->openRequisitions($q, $merge),
            'labor_cost' => $this->laborCost($q, $merge),
            'salary_distribution' => $this->salaryDistribution($q, $merge),
            'diversity_sex' => $this->distribution($q, 'COALESCE(f.sex, \'unspecified\')', $merge),
            'diversity_age' => $this->distribution($q, $this->ageBand(), $merge),
            default => throw new AyniException('not_found', 404),
        };
    }

    /**
     * @param  array<int, string>  $merge
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function dim(AnalyticsQuery $q, array $merge): array
    {
        if ($q->groupBy === null) {
            return ["'".self::ALL."'", []];
        }
        $col = 'COALESCE(f.'.$q->groupBy.'_id::text, \'\')';
        if ($merge === []) {
            return [$col, []];
        }

        return ["CASE WHEN {$col} IN (".implode(',', array_fill(0, count($merge), '?')).") THEN '".self::OTHERS."' ELSE {$col} END", $merge];
    }

    /**
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function headcountAtClose(AnalyticsQuery $q, string $kind, array $merge): array
    {
        $close = $this->closeDate($q);

        return $close === null ? [] : $this->headcountAt($q, $close, $kind, $merge);
    }

    /**
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function headcountAt(AnalyticsQuery $q, string $date, string $kind, array $merge): array
    {
        [$dim, $db] = $this->dim($q, $merge);
        [$where, $wb] = $q->where();
        $k = $kind === 'employee' ? "f.employment_kind = 'employee'" : "f.employment_kind <> 'employee'";
        $out = [];
        foreach (DB::select("SELECT {$dim} AS k, count(*) AS n FROM analytics_headcount_facts f WHERE f.snapshot_date = ?::date AND {$k} AND {$where} GROUP BY 1", [...$db, $date, ...$wb]) as $r) {
            $out[(string) $r->k] = ['value' => (int) $r->n, 'population' => (int) $r->n];
        }

        return $out;
    }

    /**
     * Dotación promedio: cierre del mes anterior al periodo y cierre de cada mes del periodo.
     *
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function averageHeadcount(AnalyticsQuery $q, array $merge): array
    {
        $closes = array_values($q->closes(true));
        if ($closes === []) {
            return [];
        }
        $sum = [];
        foreach ($closes as $date) {
            foreach ($this->headcountAt($q, $date, 'employee', $merge) as $key => $v) {
                $sum[$key] = ($sum[$key] ?? 0) + (int) $v['value'];
            }
        }
        $out = [];
        foreach ($sum as $key => $total) {
            $out[$key] = ['value' => $total / count($closes), 'population' => (int) round($total / count($closes))];
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function events(AnalyticsQuery $q, string $kind, string $agg, array $merge): array
    {
        [$dim, $db] = $this->dim($q, $merge);
        [$where, $wb] = $q->where();
        $expr = match ($agg) {
            'sum' => 'sum(f.quantity)',
            'avg' => 'avg(f.quantity)',
            default => 'count(*)',
        };
        $out = [];
        $rows = DB::select("SELECT {$dim} AS k, {$expr}::float AS v, count(*) AS n FROM analytics_event_facts f
            WHERE f.kind = ? AND f.fact_date BETWEEN ?::date AND ?::date AND {$where} GROUP BY 1", [...$db, $kind, $q->start->toDateString(), $q->end->toDateString(), ...$wb]);
        foreach ($rows as $r) {
            $out[(string) $r->k] = ['value' => (float) $r->v, 'population' => (int) $r->n];
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function openRequisitions(AnalyticsQuery $q, array $merge): array
    {
        $close = $this->closeDate($q);
        if ($close === null) {
            return [];
        }
        [$dim, $db] = $this->dim($q, $merge);
        [$where, $wb] = $q->where();
        $out = [];
        foreach (DB::select("SELECT {$dim} AS k, count(*) AS n FROM analytics_event_facts f WHERE f.kind = 'open_requisition' AND f.fact_date = ?::date AND {$where} GROUP BY 1", [...$db, $close, ...$wb]) as $r) {
            $out[(string) $r->k] = ['value' => (int) $r->n, 'population' => (int) $r->n];
        }

        return $out;
    }

    /**
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function tenure(AnalyticsQuery $q, array $merge): array
    {
        $close = $this->closeDate($q);
        if ($close === null) {
            return [];
        }
        [$dim, $db] = $this->dim($q, $merge);
        [$where, $wb] = $q->where();
        $out = [];
        $rows = DB::select("SELECT {$dim} AS k, avg((f.snapshot_date - f.hire_date) / 365.25)::float AS v, count(*) AS n FROM analytics_headcount_facts f
            WHERE f.snapshot_date = ?::date AND f.employment_kind = 'employee' AND {$where} GROUP BY 1", [...$db, $close, ...$wb]);
        foreach ($rows as $r) {
            $out[(string) $r->k] = ['value' => round((float) $r->v, 2), 'population' => (int) $r->n];
        }

        return $out;
    }

    /**
     * Costo laboral por moneda (montos exactos como texto decimal, regla 12).
     *
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function laborCost(AnalyticsQuery $q, array $merge): array
    {
        [$dim, $db] = $this->dim($q, $merge);
        [$where, $wb] = $q->where();
        $out = [];
        $rows = DB::select("SELECT {$dim} AS k, COALESCE(f.currency, '') AS currency, round(sum(f.quantity), 2)::text AS amount, count(DISTINCT f.employment_id) AS n
            FROM analytics_event_facts f WHERE f.kind = 'labor_cost' AND f.fact_date BETWEEN ?::date AND ?::date AND {$where} GROUP BY 1, 2 ORDER BY 2",
            [...$db, $q->start->toDateString(), $q->end->toDateString(), ...$wb]);
        foreach ($rows as $r) {
            $key = (string) $r->k;
            $value = is_array($out[$key]['value'] ?? null) ? $out[$key]['value'] : [];
            $value[] = ['amount' => (string) $r->amount, 'currency' => (string) $r->currency];
            $out[$key] = ['value' => $value, 'population' => max((int) ($out[$key]['population'] ?? 0), (int) $r->n)];
        }

        return $out;
    }

    /**
     * Cuartiles del sueldo base vigente al cierre, por moneda.
     *
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function salaryDistribution(AnalyticsQuery $q, array $merge): array
    {
        $close = $this->closeDate($q);
        if ($close === null) {
            return [];
        }
        [$dim, $db] = $this->dim($q, $merge);
        [$where, $wb] = $q->where();
        $out = [];
        $rows = DB::select("SELECT {$dim} AS k, f.currency, count(*) AS n,
                round(percentile_cont(0.25) WITHIN GROUP (ORDER BY f.base_salary)::numeric, 2)::text AS p25,
                round(percentile_cont(0.5) WITHIN GROUP (ORDER BY f.base_salary)::numeric, 2)::text AS median,
                round(percentile_cont(0.75) WITHIN GROUP (ORDER BY f.base_salary)::numeric, 2)::text AS p75
            FROM analytics_headcount_facts f WHERE f.snapshot_date = ?::date AND f.employment_kind = 'employee' AND f.base_salary IS NOT NULL AND {$where}
            GROUP BY 1, 2 ORDER BY 2", [...$db, $close, ...$wb]);
        $min = $this->minimumGroup();
        foreach ($rows as $r) {
            $key = (string) $r->k;
            $value = is_array($out[$key]['value'] ?? null) ? $out[$key]['value'] : [];
            // Una moneda con menos personas que el mínimo tampoco se muestra (RN-ANA-03).
            if ((int) $r->n >= $min) {
                $value[] = ['currency' => (string) $r->currency, 'p25' => (string) $r->p25, 'median' => (string) $r->median, 'p75' => (string) $r->p75, 'population' => (int) $r->n];
            }
            $out[$key] = ['value' => $value, 'population' => (int) ($out[$key]['population'] ?? 0) + (int) $r->n];
        }

        return $out;
    }

    /**
     * Distribución de la dotación al cierre por categoría; las categorías bajo el mínimo se agrupan y, si aun así no
     * llegan, se ocultan (RN-ANA-03 · RN-ANA-06).
     *
     * @param  array<int, string>  $merge
     * @return array<string, array{value: mixed, population: int}>
     */
    private function distribution(AnalyticsQuery $q, string $category, array $merge): array
    {
        $close = $this->closeDate($q);
        if ($close === null) {
            return [];
        }
        [$dim, $db] = $this->dim($q, $merge);
        [$where, $wb] = $q->where();
        $rows = DB::select("SELECT {$dim} AS k, {$category} AS c, count(*) AS n FROM analytics_headcount_facts f
            WHERE f.snapshot_date = ?::date AND f.employment_kind = 'employee' AND {$where} GROUP BY 1, 2 ORDER BY 2", [...$db, $close, ...$wb]);
        $min = $this->minimumGroup();
        $bySegment = [];
        foreach ($rows as $r) {
            $bySegment[(string) $r->k][(string) $r->c] = (int) $r->n;
        }
        $out = [];
        foreach ($bySegment as $key => $cats) {
            $total = array_sum($cats);
            $value = [];
            $grouped = 0;
            foreach ($cats as $c => $n) {
                if ($n < $min) {
                    $grouped += $n;

                    continue;
                }
                $value[] = ['key' => $c, 'value' => $n, 'share_pct' => round($n * 100 / $total, 1)];
            }
            if ($grouped >= $min) {
                $value[] = ['key' => self::OTHERS, 'value' => $grouped, 'share_pct' => round($grouped * 100 / $total, 1)];
            } elseif ($grouped > 0) {
                $value[] = ['key' => self::OTHERS, 'value' => null, 'share_pct' => null, 'suppressed' => true];
            }
            $out[$key] = ['value' => $value, 'population' => $total];
        }

        return $out;
    }

    private function ageBand(): string
    {
        $age = '(EXTRACT(YEAR FROM f.snapshot_date)::int - f.birth_year)';

        return "CASE WHEN f.birth_year IS NULL THEN 'unknown' WHEN {$age} < 30 THEN 'under_30' WHEN {$age} < 45 THEN '30_44' WHEN {$age} < 60 THEN '45_59' ELSE '60_plus' END";
    }

    /**
     * @param  array<string, array{value: mixed, population: int}>  $num
     * @param  array<string, array{value: mixed, population: int}>  $den
     * @return array<string, array{value: mixed, population: int}>
     */
    private function ratio(array $num, array $den, int $factor): array
    {
        $out = [];
        foreach (array_unique(array_merge(array_keys($num), array_keys($den))) as $key) {
            $d = (float) ($den[$key]['value'] ?? 0);
            $n = (float) ($num[$key]['value'] ?? 0);
            $out[(string) $key] = ['value' => $d > 0 ? round($n * $factor / $d, 2) : null, 'population' => (int) ($den[$key]['population'] ?? 0)];
        }

        return $out;
    }

    /**
     * @param  array<string, array{value: mixed, population: int}>  $a
     * @param  array<string, array{value: mixed, population: int}>  $b
     * @return array<string, array{value: mixed, population: int}>
     */
    private function sum(array $a, array $b): array
    {
        foreach ($b as $key => $v) {
            $a[$key] = ['value' => (float) ($a[$key]['value'] ?? 0) + (float) $v['value'], 'population' => (int) ($a[$key]['population'] ?? 0) + $v['population']];
        }

        return $a;
    }

    /**
     * @param  array<string, array{value: mixed, population: int}>  $values
     * @return array<string, array{value: mixed, population: int}>
     */
    private function zero(AnalyticsQuery $q, array $values): array
    {
        return $q->groupBy === null && $values === [] ? [self::ALL => ['value' => 0, 'population' => 0]] : $values;
    }

    /**
     * @param  array<string, array{value: mixed, population: int}>  $values
     * @return array<string, array{value: mixed, population: int}>
     */
    private function round(array $values, int $decimals): array
    {
        foreach ($values as $key => $v) {
            $values[$key]['value'] = $v['value'] === null ? null : ($decimals === 0 ? (int) round((float) $v['value']) : round((float) $v['value'], $decimals));
        }

        return $values;
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, string>
     */
    private function labels(string $group, array $keys): array
    {
        $ids = array_values(array_filter($keys, fn (string $k): bool => preg_match('/^[0-9a-f-]{36}$/i', $k) === 1));
        if ($ids === []) {
            return [];
        }
        [$table, $col] = match ($group) {
            'legal_entity' => ['legal_entities', 'legal_name'],
            'site' => ['sites', 'name'],
            'org_unit' => ['org_units', 'name'],
            default => ['job_profiles', 'name'],
        };

        /** @var array<string, string> */
        return DB::table($table)->whereIn('id', $ids)->pluck($col, 'id')->map(fn ($v): string => (string) $v)->all();
    }

    private function logAccess(string $code): void
    {
        if (isset($this->logged[$code])) {
            return;
        }
        $this->logged[$code] = true;
        DB::table('data_access_logs')->insert([
            'tenant_id' => TenancyScope::requireTenant(), 'user_id' => request()->user()?->getAuthIdentifier(), 'access_kind' => 'view',
            'data_category' => self::SENSITIVE[$code], 'entity_type' => 'metric', 'fields' => '{'.$code.'}', 'purpose' => 'analytics',
            'ip' => request()->ip(), 'occurred_at' => CarbonImmutable::now()->format('Y-m-d H:i:s.uP'),
        ]);
    }
}
