<?php

namespace App\Modules\Analytics\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ANA-2 a ANA-4 · Consultas analíticas: catálogo, tablero ejecutivo (tendencia y comparación con el periodo anterior),
 * consulta libre por indicador y segmento, desglose, opciones de filtro del alcance, vistas guardadas y cargas.
 * Todo el cálculo es del servidor; la pantalla solo formatea.
 */
final class AnalyticsService
{
    /** Indicadores del tablero ejecutivo (se muestran los que el usuario puede ver). */
    public const EXECUTIVE = ['headcount', 'hires', 'terminations', 'turnover_rate', 'avg_tenure_years', 'absence_days_per_employee',
        'overtime_hours', 'labor_cost', 'open_requisitions', 'time_to_fill_days', 'training_completions', 'sst_accidents'];

    /** Indicadores con tendencia mensual en el tablero ejecutivo. */
    private const TRENDS = ['headcount', 'hires', 'terminations', 'turnover_rate'];

    public function __construct(
        private readonly MetricCatalog $catalog,
        private readonly MetricEngine $engine,
        private readonly AnalyticsLoader $loader,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function executive(string $userId, EffectivePermissions $permissions, array $input): array
    {
        $this->loader->ensureLoaded();
        $q = AnalyticsQuery::from($userId, $input)->withGroup(null);
        $previous = $q->previous();
        $kpis = [];
        foreach (self::EXECUTIVE as $code) {
            $metric = $this->catalog->find($code, $permissions);
            if ($metric === null) {
                continue;
            }
            $kpis[] = $this->kpi($metric, $q, $previous, in_array($code, self::TRENDS, true));
        }

        return ['period' => $q->label(), 'previous_period' => $previous->label(), 'filters' => (object) $q->filters,
            'minimum_group' => $this->engine->minimumGroup(), 'kpis' => $kpis, 'load' => $this->lastLoad()];
    }

    /**
     * ANA-4 · Uno o varios indicadores con filtros y, si se pide, por segmento.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function query(string $userId, EffectivePermissions $permissions, array $input): array
    {
        $codes = $input['metrics'] ?? null;
        if (! is_array($codes) || $codes === [] || count($codes) > 20) {
            throw ValidationException::withMessages(['metrics' => [(string) trans('analytics.errors.metrics_required')]]);
        }
        $q = AnalyticsQuery::from($userId, $input);
        $metrics = [];
        foreach ($codes as $code) {
            $metric = is_string($code) ? $this->catalog->find($code, $permissions) : null;
            if ($metric === null) {
                throw ValidationException::withMessages(['metrics' => [(string) trans('analytics.errors.metric_unavailable', ['metric' => is_string($code) ? $code : '?'])]]);
            }
            $metrics[] = $metric;
        }
        $this->loader->ensureLoaded();
        $previous = $q->previous();
        $compare = filter_var($input['compare'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $trend = filter_var($input['trend'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $out = [];
        foreach ($metrics as $metric) {
            $row = $metric + $this->engine->compute((string) $metric['code'], $q);
            if ($compare && $q->groupBy === null) {
                $prev = $this->engine->compute((string) $metric['code'], $previous);
                $row['previous_value'] = $prev['value'];
                $row['delta'] = $this->delta($row['value'], $prev['value']);
            }
            if ($trend) {
                $row['trend'] = $this->engine->series((string) $metric['code'], $q);
            }
            $out[] = $row;
        }

        return ['period' => $q->label(), 'previous_period' => $previous->label(), 'group_by' => $q->groupBy, 'filters' => (object) $q->filters,
            'minimum_group' => $this->engine->minimumGroup(), 'metrics' => $out, 'load' => $this->lastLoad()];
    }

    /**
     * ANA-3 · Listado que explica un indicador.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function drillDown(string $userId, EffectivePermissions $permissions, array $input): array
    {
        $code = $input['metric'] ?? null;
        $metric = is_string($code) ? $this->catalog->find($code, $permissions) : null;
        if ($metric === null) {
            throw ValidationException::withMessages(['metric' => [(string) trans('analytics.errors.metric_unavailable', ['metric' => is_string($code) ? $code : '?'])]]);
        }
        $segment = $input['segment'] ?? null;
        if ($segment !== null && (! is_string($segment) || preg_match('/^[0-9a-f-]{36}$/i', $segment) !== 1)) {
            throw ValidationException::withMessages(['segment' => [(string) trans('analytics.errors.filter_invalid')]]);
        }
        $this->loader->ensureLoaded();
        $q = AnalyticsQuery::from($userId, $input);
        $rows = $this->engine->drillDown((string) $metric['code'], $q, $segment, 500);

        return ['metric' => $metric, 'period' => $q->label(), 'rows' => $rows, 'total' => count($rows), 'truncated' => count($rows) >= 500];
    }

    /**
     * ANA-4 · Opciones de filtro dentro del alcance del usuario.
     *
     * @return array<string, mixed>
     */
    public function filterOptions(string $userId): array
    {
        $scope = app(DataScope::class);
        $entities = $scope->legalEntityIds($userId, 'analytics.metrics.view');
        $employments = $scope->employmentScope($userId, 'analytics.metrics.view');
        $q = fn (string $table) => DB::table($table)->whereNull('deleted_at');
        $legal = $q('legal_entities')->when($entities !== null, fn ($b) => $b->whereIn('id', $entities))->orderBy('legal_name')->get(['id', 'legal_name as name']);
        $sites = $q('sites')->when($entities !== null, fn ($b) => $b->whereIn('legal_entity_id', $entities))->orderBy('name')->get(['id', 'name', 'legal_entity_id']);
        $units = $q('org_units')->where('status', 'active')->orderBy('name')->get(['id', 'name', 'parent_id']);
        $profiles = $q('job_profiles')->where('status', 'active')->orderBy('name')->get(['id', 'name']);
        // Jefes: quienes tienen subordinados en la foto más reciente, dentro del alcance.
        $last = DB::table('analytics_headcount_facts')->max('snapshot_date');
        $managers = collect();
        if ($last !== null) {
            $mq = DB::table('analytics_headcount_facts as f')
                ->join('employments as e', 'e.id', '=', 'f.manager_employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
                ->where('f.snapshot_date', $last);
            if ($employments !== null) {
                $mq->whereRaw('f.manager_employment_id IN ('.$employments[0].')', $employments[1]);
            }
            $managers = $mq->distinct()->orderBy('name')->get(['e.id', DB::raw("concat_ws(' ', p.first_names, p.paternal_surname) as name")]);
        }

        return ['legal_entities' => $legal, 'sites' => $sites, 'org_units' => $units, 'job_profiles' => $profiles, 'managers' => $managers,
            'group_by' => AnalyticsQuery::GROUPS];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function views(string $userId): array
    {
        return DB::table('analytics_saved_views')->where('owner_user_id', $userId)->whereNull('deleted_at')->orderBy('name')->get()
            ->map(fn (\stdClass $v): array => $this->presentView($v))->all();
    }

    /**
     * ANA-4 · Guarda la combinación de filtros como vista (se valida igual que una consulta).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function saveView(string $userId, array $input): array
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $filters = $input['filters'] ?? null;
        $errors = [];
        if ($name === '' || mb_strlen($name) > 120) {
            $errors['name'][] = (string) trans('analytics.errors.name_required');
        }
        if (! is_array($filters)) {
            $errors['filters'][] = (string) trans('analytics.errors.filter_invalid');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        /** @var array<string, mixed> $filters */
        $q = AnalyticsQuery::from($userId, $filters);
        $clean = $q->filters + array_filter(['from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null, 'group_by' => $q->groupBy], fn ($v) => is_string($v) && $v !== '');
        $id = (string) DB::table('analytics_saved_views')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'owner_user_id' => $userId, 'name' => $name,
            'filters' => json_encode((object) $clean, JSON_THROW_ON_ERROR),
        ], 'id');
        $this->audit->record('analytics.view_saved', 'analytics_saved_view', $id, null, ['name' => $name, 'filters' => $clean]);

        return $this->presentView(DB::table('analytics_saved_views')->where('id', $id)->first() ?? throw new AyniException('not_found', 404));
    }

    public function deleteView(string $userId, string $id): void
    {
        $view = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? DB::table('analytics_saved_views')->where('id', $id)->whereNull('deleted_at')->first() : null;
        if ($view === null || (string) $view->owner_user_id !== $userId) {
            throw new AyniException('not_found', 404);
        }
        DB::table('analytics_saved_views')->where('id', $id)->update(['deleted_at' => now()]);
        $this->audit->record('analytics.view_deleted', 'analytics_saved_view', $id, ['name' => $view->name], null);
    }

    /**
     * @return array<string, mixed>
     */
    public function refresh(): array
    {
        $id = $this->loader->full('manual');
        $this->audit->record('analytics.refreshed', 'analytics_load_run', $id, null, ['mode' => 'full']);

        return $this->presentRun(DB::table('analytics_load_runs')->where('id', $id)->first() ?? throw new AyniException('not_found', 404));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadRuns(): array
    {
        return DB::table('analytics_load_runs')->orderByDesc('started_at')->orderByDesc('id')->limit(50)->get()
            ->map(fn (\stdClass $r): array => $this->presentRun($r))->all();
    }

    /**
     * @param  array<string, mixed>  $metric
     * @return array<string, mixed>
     */
    private function kpi(array $metric, AnalyticsQuery $q, AnalyticsQuery $previous, bool $trend): array
    {
        $code = (string) $metric['code'];
        $now = $this->engine->compute($code, $q);
        $prev = $this->engine->compute($code, $previous);

        return $metric + [
            'value' => $now['value'], 'population' => $now['population'], 'suppressed' => $now['suppressed'],
            'previous_value' => $prev['value'], 'delta' => $this->delta($now['value'], $prev['value']),
            'trend' => $trend ? $this->engine->series($code, $q) : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function delta(mixed $now, mixed $prev): ?array
    {
        if (! is_numeric($now) || ! is_numeric($prev)) {
            return null;
        }
        $diff = round((float) $now - (float) $prev, 2);

        return ['absolute' => $diff, 'pct' => (float) $prev == 0.0 ? null : round($diff * 100 / abs((float) $prev), 1)];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastLoad(): ?array
    {
        $r = DB::table('analytics_load_runs')->orderByDesc('started_at')->orderByDesc('id')->first();

        return $r === null ? null : $this->presentRun($r);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentRun(\stdClass $r): array
    {
        return ['id' => (string) $r->id, 'mode' => (string) $r->mode, 'trigger' => (string) $r->trigger, 'employment_id' => $r->employment_id,
            'started_at' => self::iso($r->started_at), 'finished_at' => self::iso($r->finished_at), 'status' => (string) $r->status,
            'rows_written' => (int) $r->rows_written, 'error' => $r->error];
    }

    /**
     * @return array<string, mixed>
     */
    private function presentView(\stdClass $v): array
    {
        $filters = json_decode((string) $v->filters, true);

        return ['id' => (string) $v->id, 'name' => (string) $v->name, 'filters' => (object) (is_array($filters) ? $filters : []), 'created_at' => self::iso($v->created_at)];
    }

    public static function iso(mixed $v): ?string
    {
        return $v === null ? null : (new \DateTimeImmutable((string) $v))->format(DATE_ATOM);
    }
}
