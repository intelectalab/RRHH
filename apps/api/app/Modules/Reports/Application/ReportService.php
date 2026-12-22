<?php

namespace App\Modules\Reports\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Reports\SavedReportWidgets;
use App\Shared\Settings\ParameterResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * RPT-1 a RPT-4 · Centro de reportes, constructor, permisos sobre datos sensibles y reportes guardados y compartidos.
 *  - Un reporte se guarda con su definición; solo su dueño (o quien recibió permiso de edición) lo cambia.
 *  - Compartido con personas o roles puede ser de solo ejecución; cada persona lo ejecuta con sus propios permisos y
 *    alcance y las columnas no permitidas se omiten (RN-RPT-02).
 *  - Si supera el límite de filas (reportes.limite_filas) se ejecuta en segundo plano y avisa con un enlace (RN-RPT-07).
 *  - Cada ejecución queda en report_runs; con campos sensibles, también en el registro de accesos (regla 7).
 */
final class ReportService implements SavedReportWidgets
{
    public const RUN_READY = 'reports.run_ready';

    public const RUN_FAILED = 'reports.run_failed';

    public function __construct(
        private readonly ReportEngine $engine,
        private readonly PredefinedReports $predefined,
        private readonly AuditLogger $audit,
        private readonly ParameterResolver $parameters,
        private readonly OutboxService $outbox,
        private readonly PermissionResolver $resolver,
        private readonly Notifier $notifier,
    ) {}

    // ---- Reportes guardados ----

    /**
     * @param  array<string, string>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function list(string $userId, array $filters): array
    {
        $q = $this->visibleQuery($userId);
        if (($filters['q'] ?? '') !== '') {
            $q->where('d.name', 'ilike', '%'.addcslashes($filters['q'], '%_\\').'%');
        }
        if (($filters['source'] ?? '') !== '') {
            $q->where('d.data_source', $filters['source']);
        }

        return $q->orderBy('d.name')->get()->map(fn (\stdClass $d): array => $this->present($d, $userId))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->find($userId, $id), $userId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, EffectivePermissions $permissions, array $input): array
    {
        $name = $this->name($input, true);
        $norm = $this->engine->normalize($input, $permissions, true);

        return DB::transaction(function () use ($userId, $input, $name, $norm, $permissions): array {
            $id = (string) DB::table('report_definitions')->insertGetId($this->row($name, $input, $norm, $permissions) + [
                'tenant_id' => TenancyScope::requireTenant(), 'kind' => 'custom', 'owner_user_id' => $userId, 'is_shared' => false,
            ], 'id');
            $this->audit->record('report.created', 'report_definition', $id, null, ['name' => $name, 'definition' => $norm['definition']]);

            return $this->show($userId, $id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, EffectivePermissions $permissions, string $id, array $input): array
    {
        $report = $this->find($userId, $id);
        if (! $this->canEdit($report, $userId)) {
            throw new AyniException('forbidden', 403);
        }
        $current = $this->definitionOf($report);
        $merged = array_merge($current, array_intersect_key($input, array_flip(['source', 'fields', 'filters', 'group_by', 'metrics', 'visualization'])));
        $name = array_key_exists('name', $input) ? $this->name($input, true) : (string) $report->name;
        $norm = $this->engine->normalize($merged, $permissions, true);
        $input += ['description' => $report->description];

        return DB::transaction(function () use ($userId, $id, $report, $input, $name, $norm, $current, $permissions): array {
            DB::table('report_definitions')->where('id', $id)->update($this->row($name, $input, $norm, $permissions) + ['updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit->record('report.updated', 'report_definition', $id, ['name' => $report->name, 'definition' => $current], ['name' => $name, 'definition' => $norm['definition']]);

            return $this->show($userId, $id);
        });
    }

    public function delete(string $userId, string $id): void
    {
        $report = $this->find($userId, $id);
        if ((string) $report->owner_user_id !== $userId) {
            throw new AyniException('forbidden', 403);
        }
        DB::transaction(function () use ($id, $report): void {
            DB::table('report_definitions')->where('id', $id)->update(['deleted_at' => now()]);
            DB::table('report_schedules')->where('report_definition_id', $id)->update(['is_active' => false, 'updated_at' => now()]);
            $this->audit->record('report.deleted', 'report_definition', $id, ['name' => $report->name], null);
        });
    }

    /**
     * RPT-4 · Reemplaza con quién se comparte el reporte (personas o roles; edición opcional).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function share(string $userId, string $id, array $input): array
    {
        $report = $this->find($userId, $id);
        if ((string) $report->owner_user_id !== $userId) {
            throw new AyniException('forbidden', 403);
        }
        $shares = $input['shares'] ?? null;
        if (! is_array($shares) || count($shares) > 100) {
            throw ValidationException::withMessages(['shares' => [(string) trans('reports.errors.shares_invalid')]]);
        }
        $clean = [];
        $errors = [];
        foreach (array_values($shares) as $i => $s) {
            $user = is_array($s) ? ($s['user_id'] ?? null) : null;
            $role = is_array($s) ? ($s['role_id'] ?? null) : null;
            $ok = (is_string($user) xor is_string($role))
                && (is_string($user) ? preg_match('/^[0-9a-f-]{36}$/i', $user) === 1 && $user !== $userId && DB::table('users')->where('id', $user)->exists()
                    : preg_match('/^[0-9a-f-]{36}$/i', (string) $role) === 1 && DB::table('roles')->where('id', $role)->whereNull('deleted_at')->exists());
            if (! $ok || (array_key_exists('can_edit', $s) && ! is_bool($s['can_edit']))) {
                $errors["shares.{$i}"][] = (string) trans('reports.errors.share_invalid');

                continue;
            }
            $clean[] = ['user_id' => is_string($user) ? $user : null, 'role_id' => is_string($role) ? $role : null, 'can_edit' => ($s['can_edit'] ?? false) === true];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($userId, $id, $clean): array {
            $before = DB::table('report_shares')->where('report_definition_id', $id)->get(['user_id', 'role_id', 'can_edit'])->map(fn ($r) => (array) $r)->all();
            DB::table('report_shares')->where('report_definition_id', $id)->delete();
            foreach ($clean as $s) {
                DB::table('report_shares')->insert($s + ['tenant_id' => TenancyScope::requireTenant(), 'report_definition_id' => $id, 'shared_by_user_id' => $userId]);
            }
            DB::table('report_definitions')->where('id', $id)->update(['is_shared' => $clean !== [], 'updated_at' => now()]);
            $this->audit->record('report.shared', 'report_definition', $id, ['shares' => $before], ['shares' => $clean]);

            return $this->show($userId, $id);
        });
    }

    // ---- RPT-1 · Centro de reportes ----

    /**
     * @param  array<string, string>  $filters
     * @return array<string, mixed>
     */
    public function catalog(string $userId, EffectivePermissions $permissions, array $filters): array
    {
        $favorites = DB::table('report_favorites')->where('user_id', $userId)->pluck('report_key')->map(fn ($k): string => (string) $k)->all();
        $term = mb_strtolower(trim($filters['q'] ?? ''));
        $category = $filters['category'] ?? '';
        $out = [];
        foreach ($this->predefined->visible($permissions) as $code => $r) {
            $name = (string) trans('reports.predefined.'.$code.'.name');
            $description = (string) trans('reports.predefined.'.$code.'.description');
            if ($category !== '' && $r['category'] !== $category) {
                continue;
            }
            if ($term !== '' && ! str_contains(mb_strtolower($name.' '.$description), $term)) {
                continue;
            }
            $out[] = ['code' => $code, 'key' => 'predefined:'.$code, 'name' => $name, 'description' => $description, 'category' => $r['category'],
                'source' => $r['source'], 'parameters' => $r['parameters'], 'visualization' => $r['visualization'], 'is_favorite' => in_array('predefined:'.$code, $favorites, true)];
        }
        $categories = array_values(array_unique(array_map(fn (array $r): string => (string) $r['category'], $this->predefined->visible($permissions))));

        return ['reports' => $out, 'categories' => $categories, 'favorites' => $favorites];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function favorite(string $userId, array $input): array
    {
        $key = $input['report_key'] ?? null;
        $on = $input['favorite'] ?? true;
        if (! is_string($key) || preg_match('/^(predefined:[a-z_]{1,60}|report:[0-9a-f-]{36})$/', $key) !== 1 || ! is_bool($on)) {
            throw ValidationException::withMessages(['report_key' => [(string) trans('reports.errors.favorite_invalid')]]);
        }
        if (str_starts_with($key, 'predefined:') ? $this->predefined->find(substr($key, 11)) === null : $this->visibleQuery($userId)->where('d.id', substr($key, 7))->doesntExist()) {
            throw ValidationException::withMessages(['report_key' => [(string) trans('reports.errors.favorite_invalid')]]);
        }
        if ($on) {
            DB::table('report_favorites')->insertOrIgnore(['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'report_key' => $key]);
        } else {
            DB::table('report_favorites')->where('user_id', $userId)->where('report_key', $key)->delete();
        }

        return ['report_key' => $key, 'favorite' => $on];
    }

    // ---- Ejecución ----

    /**
     * RPT-2 · Vista previa del constructor (definición sin guardar, validación estricta).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function preview(string $userId, EffectivePermissions $permissions, array $input): array
    {
        $norm = $this->engine->normalize($input, $permissions, true);

        return $this->execute($norm, $userId, $permissions, ['name' => null, 'report_definition_id' => null, 'predefined_code' => null], min(200, $this->limit()), false);
    }

    /**
     * @return array<string, mixed>
     */
    public function run(string $userId, EffectivePermissions $permissions, string $id): array
    {
        $report = $this->find($userId, $id);
        $norm = $this->engine->normalize($this->definitionOf($report), $permissions, false);

        return $this->execute($norm, $userId, $permissions, ['name' => (string) $report->name, 'report_definition_id' => $id, 'predefined_code' => null], $this->limit(), true);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function runPredefined(string $userId, EffectivePermissions $permissions, array $input): array
    {
        [$code, $def] = $this->predefinedDefinition($permissions, $input);
        $norm = $this->engine->normalize($def, $permissions, false);
        $result = $this->execute($norm, $userId, $permissions, ['name' => (string) trans('reports.predefined.'.$code.'.name'), 'report_definition_id' => null, 'predefined_code' => $code], $this->limit(), true, $def['parameters']);

        return $result + ['parameters' => $def['parameters']];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: array<string, mixed>}
     */
    public function predefinedDefinition(EffectivePermissions $permissions, array $input): array
    {
        $code = $input['code'] ?? null;
        $report = is_string($code) ? $this->predefined->find($code) : null;
        if ($report === null || ! $this->predefined->allowed($report, $permissions)) {
            throw ValidationException::withMessages(['code' => [(string) trans('reports.errors.predefined_invalid')]]);
        }
        $params = $input['parameters'] ?? $input;

        return [(string) $code, $this->predefined->definition($report, is_array($params) ? $params : [])];
    }

    /**
     * Definición para la exportación (RN-RPT-08) o para un widget: reporte guardado visible o predefinido permitido.
     *
     * @param  array<string, string>  $filters
     * @return array{name: string, norm: array<string, mixed>, definition: array<string, mixed>}
     */
    public function resolveForExport(string $userId, EffectivePermissions $permissions, array $filters): array
    {
        if (($filters['report_id'] ?? '') !== '') {
            $report = $this->find($userId, $filters['report_id']);
            $def = $this->definitionOf($report);

            return ['name' => (string) $report->name, 'norm' => $this->engine->normalize($def, $permissions, false), 'definition' => $def];
        }
        [$code, $def] = $this->predefinedDefinition($permissions, ['code' => $filters['predefined_code'] ?? null, 'from' => $filters['from'] ?? null, 'to' => $filters['to'] ?? null]);

        return ['name' => (string) trans('reports.predefined.'.$code.'.name'), 'norm' => $this->engine->normalize($def, $permissions, false), 'definition' => $def];
    }

    /**
     * ANA-5 · Datos de un widget basado en un reporte guardado (las primeras filas); null si no lo puede ejecutar.
     *
     * @return array<string, mixed>|null
     */
    public function widgetData(string $userId, EffectivePermissions $permissions, string $id, int $limit = 10): ?array
    {
        if (! $permissions->has('reports.reports.run') || preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1) {
            return null;
        }
        $report = $this->visibleQuery($userId)->where('d.id', $id)->first();
        if ($report === null) {
            return null;
        }
        try {
            $norm = $this->engine->normalize($this->definitionOf($report), $permissions, false);
        } catch (ValidationException) {
            return null;
        }
        if ($limit === 0) {
            return [];
        }
        $result = $this->engine->execute($norm['definition'], $userId, $permissions, $limit);
        $this->logSensitive($norm, $result['rows'], $userId, 'view', $id);

        return ['report_id' => $id, 'name' => (string) $report->name, 'visualization' => $norm['definition']['visualization'], 'columns' => $result['columns'],
            'rows' => self::strip($result['rows']), 'truncated' => $result['truncated'], 'omitted_fields' => $norm['omitted']];
    }

    /**
     * @param  array{definition: array<string, mixed>, omitted: array<int, string>, sensitive: array<int, string>}  $norm
     * @param  array{name: string|null, report_definition_id: string|null, predefined_code: string|null}  $context
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed>
     */
    private function execute(array $norm, string $userId, EffectivePermissions $permissions, array $context, int $limit, bool $record, array $parameters = []): array
    {
        /** @var array{source: string, fields: array<int, string>, filters: array<int, array{field: string, op: string, value: mixed}>, group_by: array<int, string>, metrics: array<int, array{op: string, field: string|null}>, visualization: string} $def */
        $def = $norm['definition'];
        $total = $this->engine->count($def, $userId, $permissions);
        if ($record && $total > $limit) {
            // RN-RPT-07: pasa a segundo plano; avisa con un enlace cuando termina.
            return DB::transaction(function () use ($norm, $userId, $context, $total, $parameters): array {
                $runId = $this->insertRun($context, $userId, $userId, ['definition' => $norm['definition'], 'parameters' => $parameters], 'queued', null);
                $this->outbox->record(DomainEventTypes::REPORT_RUN_REQUESTED, 'report_run', $runId, ['run_id' => $runId]);
                $this->audit->record('report.run_queued', 'report_run', $runId, null, ['report_definition_id' => $context['report_definition_id'], 'predefined_code' => $context['predefined_code'], 'row_count' => $total]);

                return ['status' => 'queued', 'run_id' => $runId, 'row_count' => $total, 'limit' => $this->limit(), 'columns' => [], 'rows' => [], 'truncated' => false,
                    'omitted_fields' => $norm['omitted'], 'visualization' => $norm['definition']['visualization'], 'executed_as_user_id' => $userId];
            });
        }
        $result = $this->engine->execute($def, $userId, $permissions, $limit);
        $runId = null;
        if ($record) {
            $runId = $this->insertRun($context, $userId, $userId, ['definition' => $def, 'parameters' => $parameters], 'completed', $result['row_count']);
            $this->audit->record('report.run', 'report_run', $runId, null, ['report_definition_id' => $context['report_definition_id'], 'predefined_code' => $context['predefined_code'],
                'row_count' => $result['row_count'], 'omitted_fields' => $norm['omitted']]);
        }
        $this->logSensitive($norm, $result['rows'], $userId, 'view', $context['report_definition_id']);

        return ['status' => 'completed', 'run_id' => $runId, 'name' => $context['name'], 'columns' => $result['columns'], 'rows' => self::strip($result['rows']),
            'row_count' => $result['row_count'], 'truncated' => $result['truncated'], 'omitted_fields' => $norm['omitted'], 'visualization' => $def['visualization'],
            'executed_as_user_id' => $userId, 'definition' => $def];
    }

    /**
     * Ejecución en segundo plano (report.run_requested): con los permisos vigentes de quien ejecuta; solo toma ejecuciones
     * en cola, así una entrega doble del evento no la repite.
     */
    public function processRun(string $runId): void
    {
        $taken = DB::table('report_runs')->where('id', $runId)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now()]);
        if ($taken === 0) {
            return;
        }
        /** @var \stdClass $run */
        $run = DB::table('report_runs')->where('id', $runId)->first();
        $userId = (string) $run->executed_as_user_id;
        $previous = app('request');
        $request = Request::create('/', 'GET');
        $request->setUserResolver(fn () => new GenericUser(['id' => $userId]));
        app()->instance('request', $request);
        try {
            $permissions = $this->resolver->for($userId);
            $params = json_decode((string) $run->parameters, true);
            $definition = is_array($params) && is_array($params['definition'] ?? null) ? $params['definition'] : [];
            $norm = $this->engine->normalize($definition, $permissions, false);
            $result = $this->engine->execute($norm['definition'], $userId, $permissions, max(1, (int) config('security.export_max_rows', 50000)));
            $this->logSensitive($norm, $result['rows'], $userId, 'view', $run->report_definition_id === null ? null : (string) $run->report_definition_id);
            DB::table('report_runs')->where('id', $runId)->update(['status' => 'completed', 'row_count' => $result['row_count'], 'finished_at' => now(),
                'result' => json_encode(['columns' => $result['columns'], 'rows' => $result['rows'], 'truncated' => $result['truncated'], 'omitted_fields' => $norm['omitted'],
                    'visualization' => $norm['definition']['visualization']], JSON_THROW_ON_ERROR)]);
            if ($run->report_schedule_id === null) {
                $this->notifier->notify(self::RUN_READY, [(string) $run->requested_by_user_id], ['report' => $this->runName($run), 'rows' => $result['row_count'], 'run_id' => $runId], 'report_run', $runId);
            }
        } catch (\Throwable $e) {
            report($e);
            DB::table('report_runs')->where('id', $runId)->update(['status' => 'failed', 'finished_at' => now(), 'error' => (string) trans('reports.errors.run_failed')]);
            if ($run->report_schedule_id === null) {
                $this->notifier->notify(self::RUN_FAILED, [(string) $run->requested_by_user_id], ['report' => $this->runName($run), 'run_id' => $runId], 'report_run', $runId);
            }
        } finally {
            app()->instance('request', $previous);
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function runs(string $userId): array
    {
        return DB::table('report_runs as r')->leftJoin('report_definitions as d', 'd.id', '=', 'r.report_definition_id')
            ->where(fn ($q) => $q->where('r.requested_by_user_id', $userId)->orWhere('r.executed_as_user_id', $userId)
                ->orWhereRaw('r.deliveries @> ?::jsonb', [json_encode([['user_id' => $userId, 'status' => 'delivered']])]))
            ->orderByDesc('r.created_at')->limit(50)->get(['r.*', 'd.name as report_name'])
            ->map(fn (\stdClass $r): array => $this->presentRun($r, false))->all();
    }

    /**
     * Resultado de una ejecución. Quien la ejecutó la ve completa; un destinatario de una entrega programada ve solo lo
     * que sus permisos vigentes permiten (RN-RPT-03): sin las columnas que no puede ver y solo las personas de su alcance
     * (en reportes agrupados con alcance menor, el reporte se recalcula con sus permisos).
     *
     * @return array<string, mixed>
     */
    public function showRun(string $userId, EffectivePermissions $permissions, string $runId): array
    {
        $run = preg_match('/^[0-9a-f-]{36}$/i', $runId) === 1 ? DB::table('report_runs as r')->leftJoin('report_definitions as d', 'd.id', '=', 'r.report_definition_id')
            ->where('r.id', $runId)->first(['r.*', 'd.name as report_name']) : null;
        if ($run === null) {
            throw new AyniException('not_found', 404);
        }
        if ((string) $run->requested_by_user_id === $userId || (string) $run->executed_as_user_id === $userId) {
            return $this->presentRun($run, true);
        }
        $deliveries = json_decode((string) ($run->deliveries ?? '[]'), true);
        $delivered = is_array($deliveries) && array_filter($deliveries, fn ($d): bool => is_array($d) && ($d['user_id'] ?? null) === $userId && ($d['status'] ?? null) === 'delivered') !== [];
        if (! $delivered || $run->status !== 'completed') {
            throw new AyniException('not_found', 404);
        }
        $out = $this->presentRun($run, true);
        $params = json_decode((string) $run->parameters, true);
        $definition = is_array($params) && is_array($params['definition'] ?? null) ? $params['definition'] : [];
        try {
            $norm = $this->engine->normalize($definition, $permissions, false);
        } catch (ValidationException) {
            throw new AyniException('not_found', 404);
        }
        $source = $this->engine->source((string) $norm['definition']['source']);
        $scope = app(DataScope::class)->employmentScope($userId, $source->permission());
        if ($norm['definition']['group_by'] !== [] && ($scope !== null || $norm['omitted'] !== [])) {
            $live = $this->engine->execute($norm['definition'], $userId, $permissions, max(1, (int) config('security.export_max_rows', 50000)));
            $out['columns'] = $live['columns'];
            $out['rows'] = self::strip($live['rows']);
        } else {
            $allowed = DB::query()->fromSub($source->query($userId, $permissions, []), 's')->pluck('__e')->map(fn ($e): string => (string) $e)->flip()->all();
            $hide = array_flip($norm['omitted']);
            $raw = json_decode((string) $run->result, true);
            $rows = is_array($raw) && is_array($raw['rows'] ?? null) ? $raw['rows'] : [];
            $out['columns'] = array_values(array_filter($out['columns'], fn (array $c): bool => ! isset($hide[$c['key']])));
            $out['rows'] = self::strip(array_values(array_map(fn (array $r): array => array_diff_key($r, $hide),
                array_filter($rows, fn ($r): bool => is_array($r) && ($norm['definition']['group_by'] !== [] || isset($allowed[(string) ($r['__e'] ?? '')]))))));
        }
        $out['omitted_fields'] = $norm['omitted'];
        $out['row_count'] = count($out['rows']);
        $this->logSensitive($norm, $out['rows'], $userId, 'view', $run->report_definition_id === null ? null : (string) $run->report_definition_id);

        return $out;
    }

    // ---- Apoyo ----

    public function visibleQuery(string $userId): Builder
    {
        $roleIds = $this->roleIds($userId);

        return DB::table('report_definitions as d')->leftJoin('users as u', 'u.id', '=', 'd.owner_user_id')->whereNull('d.deleted_at')
            ->where(fn ($q) => $q->where('d.owner_user_id', $userId)
                ->orWhereExists(fn ($s) => $s->selectRaw('1')->from('report_shares as s')->whereColumn('s.report_definition_id', 'd.id')
                    ->where(fn ($w) => $w->where('s.user_id', $userId)->when($roleIds !== [], fn ($x) => $x->orWhereIn('s.role_id', $roleIds)))))
            ->select(['d.*', 'u.display_name as owner_name']);
    }

    public function find(string $userId, string $id): \stdClass
    {
        $r = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? $this->visibleQuery($userId)->where('d.id', $id)->first() : null;

        return $r ?? throw new AyniException('not_found', 404);
    }

    public function canEdit(\stdClass $report, string $userId): bool
    {
        if ((string) $report->owner_user_id === $userId) {
            return true;
        }
        $roleIds = $this->roleIds($userId);

        return DB::table('report_shares')->where('report_definition_id', $report->id)->where('can_edit', true)
            ->where(fn ($w) => $w->where('user_id', $userId)->when($roleIds !== [], fn ($x) => $x->orWhereIn('role_id', $roleIds)))->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function definitionOf(\stdClass $report): array
    {
        $j = fn (mixed $v): mixed => $v === null ? null : json_decode((string) $v, true);
        $viz = $j($report->visualization);

        return ['source' => (string) $report->data_source, 'fields' => $j($report->fields) ?? [], 'filters' => $j($report->filters) ?? [], 'group_by' => $j($report->groupings) ?? [],
            'metrics' => $j($report->metrics) ?? [], 'visualization' => is_array($viz) ? ($viz['type'] ?? 'table') : 'table'];
    }

    /**
     * @param  array{name: string|null, report_definition_id: string|null, predefined_code: string|null}  $context
     * @param  array<string, mixed>  $parameters
     */
    public function insertRun(array $context, string $requestedBy, string $executedAs, array $parameters, string $status, ?int $rows, ?string $scheduleId = null): string
    {
        return (string) DB::table('report_runs')->insertGetId([
            'tenant_id' => TenancyScope::requireTenant(), 'report_definition_id' => $context['report_definition_id'], 'predefined_code' => $context['predefined_code'],
            'report_schedule_id' => $scheduleId, 'requested_by_user_id' => $requestedBy, 'executed_as_user_id' => $executedAs,
            'parameters' => json_encode($parameters, JSON_THROW_ON_ERROR), 'status' => $status, 'row_count' => $rows,
            'started_at' => now(), 'finished_at' => $status === 'completed' ? now() : null,
        ], 'id');
    }

    /**
     * @param  array{definition: array<string, mixed>, omitted: array<int, string>, sensitive: array<int, string>}  $norm
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function logSensitive(array $norm, array $rows, string $userId, string $channel, ?string $reportId): void
    {
        if ($norm['sensitive'] === [] || $rows === []) {
            return;
        }
        $source = $this->engine->source((string) $norm['definition']['source']);
        $catalog = $source->fields($this->resolver->for($userId));
        $category = in_array('salary', array_map(fn (string $f): string => $catalog[$f]['category'] ?? 'other', $norm['sensitive']), true) ? 'salary' : 'other';
        DB::table('data_access_logs')->insert([
            'tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => $channel, 'data_category' => $category,
            'entity_type' => 'report_definition', 'entity_id' => $reportId, 'fields' => '{'.implode(',', $norm['sensitive']).'}', 'purpose' => 'report',
            'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }

    public function limit(): int
    {
        $v = $this->parameters->value('reportes.limite_filas');

        return max(1, is_numeric($v) ? (int) $v : 2000);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public static function strip(array $rows): array
    {
        return array_map(function (array $r): array {
            unset($r['__e']);

            return $r;
        }, $rows);
    }

    /**
     * @return array<int, string>
     */
    private function roleIds(string $userId): array
    {
        $today = LocalDate::string();

        return DB::table('user_roles')->where('user_id', $userId)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $today))
            ->pluck('role_id')->map(fn ($v): string => (string) $v)->all();
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function name(array $input, bool $required): string
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if (($required && $name === '') || mb_strlen($name) > 150) {
            throw ValidationException::withMessages(['name' => [(string) trans('reports.errors.name_required')]]);
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array{definition: array<string, mixed>, omitted: array<int, string>, sensitive: array<int, string>}  $norm
     * @return array<string, mixed>
     */
    private function row(string $name, array $input, array $norm, EffectivePermissions $permissions): array
    {
        $d = $norm['definition'];
        $source = $this->engine->source((string) $d['source']);
        $catalog = $source->fields($permissions);
        $perms = array_values(array_unique(array_filter(array_map(fn (string $f): ?string => $catalog[$f]['permission'] ?? null, $norm['sensitive']))));
        $description = $input['description'] ?? null;

        return ['name' => $name, 'description' => is_string($description) ? mb_substr(trim($description), 0, 500) : null, 'data_source' => $d['source'],
            'fields' => json_encode($d['fields'], JSON_THROW_ON_ERROR), 'filters' => json_encode($d['filters'], JSON_THROW_ON_ERROR),
            'groupings' => json_encode($d['group_by'], JSON_THROW_ON_ERROR), 'metrics' => json_encode($d['metrics'], JSON_THROW_ON_ERROR),
            'visualization' => json_encode(['type' => $d['visualization']], JSON_THROW_ON_ERROR), 'contains_sensitive' => $norm['sensitive'] !== [],
            'required_permission_codes' => '{'.implode(',', $perms).'}'];
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $d, string $userId): array
    {
        $isOwner = (string) $d->owner_user_id === $userId;
        $def = $this->definitionOf($d);
        $out = ['id' => (string) $d->id, 'name' => (string) $d->name, 'description' => $d->description, 'kind' => (string) $d->kind] + $def + [
            'owner_user_id' => $d->owner_user_id, 'owner_name' => $d->owner_name ?? null, 'is_owner' => $isOwner, 'is_shared' => (bool) $d->is_shared,
            'contains_sensitive' => (bool) $d->contains_sensitive, 'can_edit' => $this->canEdit($d, $userId),
            'is_favorite' => DB::table('report_favorites')->where('user_id', $userId)->where('report_key', 'report:'.$d->id)->exists(),
            'created_at' => self::iso($d->created_at), 'updated_at' => self::iso($d->updated_at),
        ];
        if ($isOwner) {
            $out['shares'] = DB::table('report_shares as s')->leftJoin('users as u', 'u.id', '=', 's.user_id')->leftJoin('roles as r', 'r.id', '=', 's.role_id')
                ->where('s.report_definition_id', $d->id)->orderBy('s.created_at')->get(['s.id', 's.user_id', 'u.display_name as user_name', 's.role_id', 'r.name as role_name', 's.can_edit'])
                ->map(fn ($s): array => ['id' => (string) $s->id, 'user_id' => $s->user_id, 'user_name' => $s->user_name, 'role_id' => $s->role_id, 'role_name' => $s->role_name, 'can_edit' => (bool) $s->can_edit])->all();
            $out['schedules'] = app(ReportScheduler::class)->forReport((string) $d->id);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentRun(\stdClass $r, bool $withResult): array
    {
        $out = ['id' => (string) $r->id, 'report_definition_id' => $r->report_definition_id, 'predefined_code' => $r->predefined_code, 'report_schedule_id' => $r->report_schedule_id,
            'name' => $this->runName($r), 'status' => (string) $r->status, 'row_count' => $r->row_count === null ? null : (int) $r->row_count,
            'requested_by_user_id' => $r->requested_by_user_id, 'executed_as_user_id' => $r->executed_as_user_id,
            'executed_as_name' => $r->executed_as_user_id === null ? null : DB::table('users')->where('id', $r->executed_as_user_id)->value('display_name'),
            'started_at' => self::iso($r->started_at), 'finished_at' => self::iso($r->finished_at), 'error' => $r->error, 'created_at' => self::iso($r->created_at)];
        if ($withResult) {
            $raw = json_decode((string) ($r->result ?? 'null'), true);
            $out['columns'] = is_array($raw) && is_array($raw['columns'] ?? null) ? $raw['columns'] : [];
            $out['rows'] = is_array($raw) && is_array($raw['rows'] ?? null) ? self::strip(array_values(array_filter($raw['rows'], 'is_array'))) : [];
            $out['truncated'] = is_array($raw) && ($raw['truncated'] ?? false) === true;
            $out['omitted_fields'] = is_array($raw) && is_array($raw['omitted_fields'] ?? null) ? $raw['omitted_fields'] : [];
            $out['visualization'] = is_array($raw) ? ($raw['visualization'] ?? 'table') : 'table';
        }

        return $out;
    }

    private function runName(\stdClass $r): string
    {
        if (isset($r->report_name)) {
            return (string) $r->report_name;
        }
        if ($r->report_definition_id !== null) {
            return (string) DB::table('report_definitions')->where('id', $r->report_definition_id)->value('name');
        }

        return (string) trans('reports.predefined.'.$r->predefined_code.'.name');
    }

    public static function iso(mixed $v): ?string
    {
        return $v === null ? null : (new \DateTimeImmutable((string) $v))->format(DATE_ATOM);
    }
}
