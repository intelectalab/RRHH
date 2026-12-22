<?php

namespace App\Modules\Analytics\Application;

use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Reports\SavedReportWidgets;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * ANA-5 · Tableros personalizables: widgets basados en un indicador del catálogo o en un reporte guardado, con posición y
 * tamaño en una grilla (se arrastran y redimensionan en la pantalla). Plantillas distintas para RRHH, dirección,
 * manager y Payroll; cada usuario arma sus tableros y puede dejar uno por defecto, para sí o para un rol.
 *  - Un widget con datos sensibles solo se agrega con el permiso correspondiente (RN-ANA-02): si no, 422.
 *  - Al mostrar un tablero, el widget que quien lo mira no puede ver se omite (no se enmascara).
 */
final class DashboardService
{
    public const KINDS = ['kpi', 'chart', 'table', 'list', 'alert_feed', 'shortcut'];

    /** Plantillas por rol (orden de prioridad cuando la persona tiene varios roles). */
    public const TEMPLATES = [
        'rrhh' => ['headcount', 'hires', 'terminations', 'turnover_rate', 'avg_tenure_years', 'absence_days_per_employee', 'training_completions', 'open_requisitions', 'time_to_fill_days'],
        'admin_empresa' => ['headcount', 'turnover_rate', 'labor_cost', 'internal_mobility_rate', 'open_requisitions', 'sst_accidents'],
        'payroll' => ['headcount', 'labor_cost', 'salary_distribution', 'overtime_hours', 'absence_days'],
        'manager' => ['headcount', 'hires', 'terminations', 'absence_days_per_employee', 'late_days', 'overtime_hours'],
        'general' => ['headcount', 'hires', 'terminations', 'sst_accidents'],
    ];

    public function __construct(
        private readonly MetricCatalog $catalog,
        private readonly MetricEngine $engine,
        private readonly AnalyticsLoader $loader,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(string $userId): array
    {
        return $this->visibleQuery($userId)->orderByDesc('d.is_default')->orderBy('d.name')->get()
            ->map(fn (\stdClass $d): array => $this->present($d, $userId))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $userId, string $id): array
    {
        return $this->present($this->find($userId, $id), $userId);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function templates(EffectivePermissions $permissions): array
    {
        $out = [];
        foreach (self::TEMPLATES as $code => $metrics) {
            $out[] = ['code' => $code, 'name' => (string) trans('analytics.templates.'.$code),
                'metrics' => array_values(array_filter($metrics, fn (string $m): bool => $this->catalog->find($m, $permissions) !== null))];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function create(string $userId, EffectivePermissions $permissions, array $input): array
    {
        $template = $input['template'] ?? null;
        if ($template !== null && ! isset(self::TEMPLATES[$template])) {
            throw ValidationException::withMessages(['template' => [(string) trans('analytics.errors.template_invalid')]]);
        }
        $widgets = $input['widgets'] ?? null;
        if ($widgets === null && is_string($template)) {
            $widgets = $this->templateWidgets($template, $permissions);
        }
        $data = $this->validate($input, true);
        $clean = $this->validateWidgets(is_array($widgets) ? $widgets : [], $userId, $permissions);

        return DB::transaction(function () use ($userId, $data, $clean): array {
            if ($data['is_default']) {
                $this->clearDefault($userId, $data['role_id']);
            }
            $id = (string) DB::table('dashboards')->insertGetId([
                'tenant_id' => TenancyScope::requireTenant(), 'name' => $data['name'], 'owner_user_id' => $userId,
                'role_id' => $data['role_id'], 'is_default' => $data['is_default'], 'is_shared' => $data['is_shared'],
                'layout' => json_encode((object) ($data['layout'] ?? []), JSON_THROW_ON_ERROR),
            ], 'id');
            $this->writeWidgets($id, $clean);
            $this->audit->record('dashboard.created', 'dashboard', $id, null, ['name' => $data['name'], 'role_id' => $data['role_id'], 'widgets' => count($clean)]);

            return $this->show($userId, $id);
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(string $userId, EffectivePermissions $permissions, string $id, array $input): array
    {
        $dashboard = $this->find($userId, $id);
        if (! $this->canEdit($dashboard, $userId)) {
            throw new AyniException('forbidden', 403);
        }
        $data = $this->validate($input + ['name' => $dashboard->name], false);
        $clean = array_key_exists('widgets', $input) ? $this->validateWidgets(is_array($input['widgets']) ? $input['widgets'] : [], $userId, $permissions) : null;

        return DB::transaction(function () use ($userId, $id, $dashboard, $data, $clean, $input): array {
            $changes = ['name' => $data['name'], 'updated_at' => now(), 'lock_version' => DB::raw('lock_version + 1')];
            foreach (['is_default', 'is_shared'] as $flag) {
                if (array_key_exists($flag, $input)) {
                    $changes[$flag] = $data[$flag];
                }
            }
            if (array_key_exists('layout', $input)) {
                $changes['layout'] = json_encode((object) ($data['layout'] ?? []), JSON_THROW_ON_ERROR);
            }
            if (($changes['is_default'] ?? false) === true) {
                $this->clearDefault($userId, $dashboard->role_id === null ? null : (string) $dashboard->role_id);
            }
            DB::table('dashboards')->where('id', $id)->update($changes);
            if ($clean !== null) {
                DB::table('dashboard_widgets')->where('dashboard_id', $id)->delete();
                $this->writeWidgets($id, $clean);
            }
            $this->audit->record('dashboard.updated', 'dashboard', $id, ['name' => $dashboard->name], ['name' => $data['name'], 'widgets' => $clean === null ? null : count($clean)]);

            return $this->show($userId, $id);
        });
    }

    public function delete(string $userId, string $id): void
    {
        $dashboard = $this->find($userId, $id);
        if (! $this->canEdit($dashboard, $userId)) {
            throw new AyniException('forbidden', 403);
        }
        DB::table('dashboards')->where('id', $id)->update(['deleted_at' => now(), 'is_default' => false]);
        $this->audit->record('dashboard.deleted', 'dashboard', $id, ['name' => $dashboard->name], null);
    }

    /**
     * Tablero con los datos de cada widget que quien lo mira puede ver.
     *
     * @param  array<string, mixed>  $input  periodo y filtros (como una consulta)
     * @return array<string, mixed>
     */
    public function render(string $userId, EffectivePermissions $permissions, string $id, array $input): array
    {
        $dashboard = $this->show($userId, $id);

        return $this->renderWidgets($dashboard, $userId, $permissions, $input);
    }

    /**
     * ANA-5 · Tablero por defecto: el propio marcado por defecto, el de alguno de sus roles o, si no hay, la plantilla de
     * su rol (RRHH, dirección, Payroll, manager), calculada al vuelo.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function default(string $userId, EffectivePermissions $permissions, array $input): array
    {
        $roles = $this->roles($userId);
        $own = $this->visibleQuery($userId)->where('d.is_default', true)->where('d.owner_user_id', $userId)->whereNull('d.role_id')->first();
        $byRole = $own ?? ($roles === [] ? null : $this->visibleQuery($userId)->where('d.is_default', true)->whereIn('d.role_id', array_keys($roles))->orderBy('d.created_at')->first());
        if ($byRole !== null) {
            return $this->renderWidgets($this->present($byRole, $userId), $userId, $permissions, $input);
        }
        $template = 'general';
        foreach (array_keys(self::TEMPLATES) as $code) {
            if (in_array($code, $roles, true)) {
                $template = $code;
                break;
            }
        }
        $widgets = [];
        foreach ($this->templateWidgets($template, $permissions) as $i => $w) {
            $widgets[] = $w + ['id' => null, 'report_definition_id' => null, 'config' => (object) ($w['config'] ?? [])];
        }
        $virtual = ['id' => null, 'name' => (string) trans('analytics.templates.'.$template), 'template' => $template, 'owner_user_id' => null, 'owner_name' => null,
            'role_id' => null, 'role_code' => $template, 'is_default' => true, 'is_shared' => false, 'layout' => (object) [], 'widgets' => $widgets, 'can_edit' => false];

        return $this->renderWidgets($virtual, $userId, $permissions, $input);
    }

    /**
     * @param  array<string, mixed>  $dashboard
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function renderWidgets(array $dashboard, string $userId, EffectivePermissions $permissions, array $input): array
    {
        $this->loader->ensureLoaded();
        $q = AnalyticsQuery::from($userId, $input)->withGroup(null);
        $previous = $q->previous();
        $out = [];
        $omitted = 0;
        /** @var array<int, array<string, mixed>> $widgets */
        $widgets = $dashboard['widgets'];
        foreach ($widgets as $w) {
            $data = null;
            if (is_string($w['metric_code'] ?? null)) {
                $metric = $this->catalog->find($w['metric_code'], $permissions);
                if ($metric === null) {
                    $omitted++;

                    continue;
                }
                $now = $this->engine->compute($w['metric_code'], $q);
                $data = ['metric' => $metric, 'value' => $now['value'], 'population' => $now['population'], 'suppressed' => $now['suppressed']];
                if ($w['kind'] === 'chart') {
                    $data['trend'] = $this->engine->series($w['metric_code'], $q);
                } else {
                    $data['previous_value'] = $this->engine->compute($w['metric_code'], $previous)['value'];
                }
            } elseif (is_string($w['report_definition_id'] ?? null)) {
                $data = $this->reportWidget($userId, $permissions, $w['report_definition_id']);
                if ($data === null) {
                    $omitted++;

                    continue;
                }
            }
            $out[] = $w + ['data' => $data];
        }
        $dashboard['widgets'] = $out;
        $dashboard['omitted_widgets'] = $omitted;
        $dashboard['period'] = $q->label();
        $dashboard['previous_period'] = $previous->label();

        return $dashboard;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function templateWidgets(string $template, EffectivePermissions $permissions): array
    {
        $out = [];
        $i = 0;
        foreach (self::TEMPLATES[$template] as $code) {
            $metric = $this->catalog->find($code, $permissions);
            if ($metric === null) {
                continue;
            }
            $chart = in_array($code, ['headcount', 'turnover_rate', 'labor_cost'], true) && $metric['unit'] !== 'distribution';
            $out[] = ['kind' => $chart ? 'chart' : 'kpi', 'title' => (string) $metric['name'], 'metric_code' => $code, 'config' => [],
                'grid_position' => ['x' => ($i % 3) * 4, 'y' => intdiv($i, 3) * 2, 'w' => $chart ? 6 : 4, 'h' => 2]];
            $i++;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{name: string, role_id: string|null, is_default: bool, is_shared: bool, layout: array<string, mixed>|null}
     */
    private function validate(array $input, bool $creating): array
    {
        $errors = [];
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if ($name === '' || mb_strlen($name) > 120) {
            $errors['name'][] = (string) trans('analytics.errors.name_required');
        }
        $roleId = $input['role_id'] ?? null;
        if ($creating && $roleId !== null && (! is_string($roleId) || preg_match('/^[0-9a-f-]{36}$/i', $roleId) !== 1 || ! DB::table('roles')->where('id', $roleId)->whereNull('deleted_at')->exists())) {
            $errors['role_id'][] = (string) trans('analytics.errors.role_invalid');
        }
        $layout = $input['layout'] ?? null;
        if ($layout !== null && ! is_array($layout)) {
            $errors['layout'][] = (string) trans('analytics.errors.layout_invalid');
        }
        foreach (['is_default', 'is_shared'] as $flag) {
            if (array_key_exists($flag, $input) && ! is_bool($input[$flag])) {
                $errors[$flag][] = (string) trans('analytics.errors.boolean');
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        /** @var array<string, mixed>|null $layout */
        return ['name' => $name, 'role_id' => $creating && is_string($roleId) ? $roleId : null, 'is_default' => ($input['is_default'] ?? false) === true,
            'is_shared' => ($input['is_shared'] ?? false) === true, 'layout' => $layout];
    }

    /**
     * @param  array<int|string, mixed>  $widgets
     * @return array<int, array<string, mixed>>
     */
    private function validateWidgets(array $widgets, string $userId, EffectivePermissions $permissions): array
    {
        if (count($widgets) > 30) {
            throw ValidationException::withMessages(['widgets' => [(string) trans('analytics.errors.too_many_widgets')]]);
        }
        $errors = [];
        $clean = [];
        foreach (array_values($widgets) as $i => $w) {
            if (! is_array($w)) {
                $errors["widgets.{$i}"][] = (string) trans('analytics.errors.widget_invalid');

                continue;
            }
            $kind = $w['kind'] ?? null;
            if (! in_array($kind, self::KINDS, true)) {
                $errors["widgets.{$i}.kind"][] = (string) trans('analytics.errors.widget_invalid');

                continue;
            }
            $metric = $w['metric_code'] ?? null;
            $report = $w['report_definition_id'] ?? null;
            $title = is_string($w['title'] ?? null) ? trim($w['title']) : '';
            if (is_string($metric)) {
                $def = $this->catalog->find($metric, $permissions);
                if ($def === null) {
                    // RN-ANA-02: sin el permiso del dato (o con el módulo apagado) el widget no se puede agregar.
                    $errors["widgets.{$i}.metric_code"][] = (string) trans($this->catalog->exists($metric) ? 'analytics.errors.widget_not_allowed' : 'analytics.errors.metric_unavailable', ['metric' => $metric]);

                    continue;
                }
                $title = $title !== '' ? $title : (string) $def['name'];
            } elseif (is_string($report)) {
                if ($this->reportWidget($userId, $permissions, $report, 0) === null) {
                    $errors["widgets.{$i}.report_definition_id"][] = (string) trans('analytics.errors.widget_not_allowed', ['metric' => $report]);

                    continue;
                }
            } elseif (! in_array($kind, ['alert_feed', 'shortcut'], true)) {
                $errors["widgets.{$i}"][] = (string) trans('analytics.errors.widget_source_required');

                continue;
            }
            $grid = $w['grid_position'] ?? ['x' => 0, 'y' => $i * 2, 'w' => 4, 'h' => 2];
            if (! is_array($grid) || array_filter(['x', 'y', 'w', 'h'], fn (string $k): bool => ! is_int($grid[$k] ?? null) || $grid[$k] < 0 || $grid[$k] > 48) !== []
                || $grid['w'] < 1 || $grid['w'] > 12 || $grid['h'] < 1 || $grid['h'] > 8) {
                $errors["widgets.{$i}.grid_position"][] = (string) trans('analytics.errors.grid_invalid');

                continue;
            }
            $config = $w['config'] ?? [];
            $clean[] = ['kind' => $kind, 'title' => $title !== '' ? mb_substr($title, 0, 120) : (string) trans('analytics.widget_untitled'),
                'metric_code' => is_string($metric) ? $metric : null, 'report_definition_id' => is_string($report) && ! is_string($metric) ? $report : null,
                'config' => is_array($config) ? $config : [], 'grid_position' => ['x' => $grid['x'], 'y' => $grid['y'], 'w' => $grid['w'], 'h' => $grid['h']]];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    /**
     * @param  array<int, array<string, mixed>>  $widgets
     */
    private function writeWidgets(string $dashboardId, array $widgets): void
    {
        foreach ($widgets as $w) {
            DB::table('dashboard_widgets')->insert([
                'tenant_id' => TenancyScope::requireTenant(), 'dashboard_id' => $dashboardId, 'kind' => $w['kind'], 'title' => $w['title'],
                'metric_code' => $w['metric_code'], 'report_definition_id' => $w['report_definition_id'],
                'config' => json_encode((object) $w['config'], JSON_THROW_ON_ERROR), 'grid_position' => json_encode($w['grid_position'], JSON_THROW_ON_ERROR),
            ]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reportWidget(string $userId, EffectivePermissions $permissions, string $reportId, int $limit = 10): ?array
    {
        return app()->bound(SavedReportWidgets::class) ? app(SavedReportWidgets::class)->widgetData($userId, $permissions, $reportId, $limit) : null;
    }

    private function clearDefault(string $userId, ?string $roleId): void
    {
        DB::table('dashboards')->whereNull('deleted_at')->where('is_default', true)
            ->when($roleId === null, fn ($q) => $q->where('owner_user_id', $userId)->whereNull('role_id'), fn ($q) => $q->where('role_id', $roleId))
            ->update(['is_default' => false]);
    }

    private function visibleQuery(string $userId): Builder
    {
        $roleIds = array_keys($this->roles($userId));

        return DB::table('dashboards as d')->leftJoin('users as u', 'u.id', '=', 'd.owner_user_id')->leftJoin('roles as r', 'r.id', '=', 'd.role_id')
            ->whereNull('d.deleted_at')
            ->where(fn ($q) => $q->where('d.owner_user_id', $userId)->orWhere('d.is_shared', true)
                ->when($roleIds !== [], fn ($w) => $w->orWhereIn('d.role_id', $roleIds)))
            ->select(['d.*', 'u.display_name as owner_name', DB::raw('COALESCE(r.system_role_code, r.code) as role_code')]);
    }

    private function find(string $userId, string $id): \stdClass
    {
        $d = preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? $this->visibleQuery($userId)->where('d.id', $id)->first() : null;

        return $d ?? throw new AyniException('not_found', 404);
    }

    private function canEdit(\stdClass $d, string $userId): bool
    {
        return (string) $d->owner_user_id === $userId;
    }

    /**
     * Roles vigentes del usuario: id => código.
     *
     * @return array<string, string>
     */
    private function roles(string $userId): array
    {
        $today = LocalDate::string();

        /** @var array<string, string> */
        return DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->where('ur.user_id', $userId)->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->whereNull('ur.valid_from')->orWhere('ur.valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', $today))
            ->selectRaw('r.id, COALESCE(r.system_role_code, r.code) AS role_code')->pluck('role_code', 'id')->map(fn ($v): string => (string) $v)->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\stdClass $d, string $userId): array
    {
        $widgets = DB::table('dashboard_widgets')->where('dashboard_id', $d->id)->orderBy('created_at')->orderBy('id')->get()->map(function (\stdClass $w): array {
            $grid = json_decode((string) $w->grid_position, true);
            $config = json_decode((string) $w->config, true);

            return ['id' => (string) $w->id, 'kind' => (string) $w->kind, 'title' => (string) $w->title, 'metric_code' => $w->metric_code,
                'report_definition_id' => $w->report_definition_id, 'config' => (object) (is_array($config) ? $config : []), 'grid_position' => is_array($grid) ? $grid : null];
        })->all();
        $layout = json_decode((string) ($d->layout ?? '{}'), true);

        return ['id' => (string) $d->id, 'name' => (string) $d->name, 'owner_user_id' => $d->owner_user_id, 'owner_name' => $d->owner_name ?? null,
            'role_id' => $d->role_id, 'role_code' => $d->role_code ?? null, 'is_default' => (bool) $d->is_default, 'is_shared' => (bool) $d->is_shared,
            'layout' => (object) (is_array($layout) ? $layout : []), 'widgets' => $widgets, 'can_edit' => $this->canEdit($d, $userId),
            'created_at' => AnalyticsService::iso($d->created_at), 'updated_at' => AnalyticsService::iso($d->updated_at)];
    }
}
