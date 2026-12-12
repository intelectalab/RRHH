<?php

namespace App\Modules\Reports\Application;

use App\Modules\Reports\Application\Sources\ReportSource;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * RPT-2 · RPT-3 · Motor de reportes: valida una definición (fuente, campos, filtros, agrupaciones, métricas y
 * visualización) contra los campos que publica la fuente y la ejecuta en el servidor con los permisos y el alcance de
 * quien ejecuta.
 *  - Al construir o guardar, un campo sensible sin su permiso no se puede elegir (422).
 *  - Al ejecutar un reporte ajeno (compartido o programado), lo que el usuario no puede ver se omite: columnas, filtros,
 *    agrupaciones y métricas sobre esos campos (RN-RPT-02), y se informa qué se omitió.
 */
final class ReportEngine
{
    public const VISUALIZATIONS = ['table', 'bar', 'line', 'donut'];

    public const METRIC_OPS = ['count', 'sum', 'avg', 'min', 'max'];

    private const OPS = [
        'text' => ['eq', 'neq', 'in', 'contains', 'is_null', 'not_null'],
        'number' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'is_null', 'not_null'],
        'money' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'is_null', 'not_null'],
        'date' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'between', 'is_null', 'not_null'],
        'boolean' => ['eq', 'is_null', 'not_null'],
    ];

    public function __construct(private readonly ReportSourceRegistry $sources) {}

    /**
     * Valida y normaliza la definición. En modo estricto (construir, guardar) cualquier campo no permitido es un error;
     * si no, se omite y se devuelve en `omitted`.
     *
     * @param  array<string, mixed>  $def
     * @return array{definition: array{source: string, fields: array<int, string>, filters: array<int, array{field: string, op: string, value: mixed}>, group_by: array<int, string>, metrics: array<int, array{op: string, field: string|null}>, visualization: string}, omitted: array<int, string>, sensitive: array<int, string>}
     */
    public function normalize(array $def, EffectivePermissions $permissions, bool $strict): array
    {
        $errors = [];
        $sourceKey = $def['source'] ?? null;
        $source = is_string($sourceKey) ? $this->sources->get($sourceKey) : null;
        if ($source === null || ! $this->sources->usable($source, $permissions)) {
            throw ValidationException::withMessages(['source' => [(string) trans('reports.errors.source_invalid')]]);
        }
        $catalog = $source->fields($permissions);
        $omitted = [];
        $sensitive = [];
        $check = function (mixed $key, string $path) use ($catalog, $strict, &$errors, &$omitted, &$sensitive): ?string {
            if (! is_string($key) || ! isset($catalog[$key])) {
                $errors[$path][] = (string) trans('reports.errors.field_invalid', ['field' => is_string($key) ? $key : '?']);

                return null;
            }
            if (! $catalog[$key]['allowed']) {
                if ($strict) {
                    $errors[$path][] = (string) trans('reports.errors.field_not_allowed', ['field' => $key]);
                } else {
                    $omitted[] = $key;
                }

                return null;
            }
            if ($catalog[$key]['sensitive']) {
                $sensitive[] = $key;
            }

            return $key;
        };

        $fields = [];
        $rawFields = $def['fields'] ?? [];
        if (! is_array($rawFields) || count($rawFields) > 40) {
            $errors['fields'][] = (string) trans('reports.errors.fields_invalid');
            $rawFields = [];
        }
        foreach (array_values($rawFields) as $i => $f) {
            if (($k = $check($f, "fields.{$i}")) !== null) {
                $fields[] = $k;
            }
        }
        $group = [];
        $rawGroup = $def['group_by'] ?? [];
        foreach (is_array($rawGroup) ? array_values($rawGroup) : [] as $i => $g) {
            if (($k = $check($g, "group_by.{$i}")) !== null) {
                $group[] = $k;
            }
        }
        if (count($group) > 3) {
            $errors['group_by'][] = (string) trans('reports.errors.group_too_many');
        }
        $metrics = [];
        $rawMetrics = $def['metrics'] ?? [];
        foreach (is_array($rawMetrics) ? array_values($rawMetrics) : [] as $i => $m) {
            $op = is_array($m) ? ($m['op'] ?? null) : null;
            if (! in_array($op, self::METRIC_OPS, true)) {
                $errors["metrics.{$i}.op"][] = (string) trans('reports.errors.metric_invalid');

                continue;
            }
            $field = $m['field'] ?? null;
            if ($op === 'count') {
                $metrics[] = ['op' => 'count', 'field' => null];

                continue;
            }
            $k = $check($field, "metrics.{$i}.field");
            if ($k === null) {
                continue;
            }
            $type = $catalog[$k]['type'];
            if (! in_array($type, ['number', 'money'], true) && ! (in_array($op, ['min', 'max'], true) && $type === 'date')) {
                $errors["metrics.{$i}.field"][] = (string) trans('reports.errors.metric_field_type', ['field' => $k]);

                continue;
            }
            $metrics[] = ['op' => $op, 'field' => $k];
        }
        if ($group !== [] && $metrics === []) {
            $metrics[] = ['op' => 'count', 'field' => null];
        }
        $filters = [];
        $rawFilters = $def['filters'] ?? [];
        foreach (is_array($rawFilters) ? array_values($rawFilters) : [] as $i => $f) {
            $k = $check(is_array($f) ? ($f['field'] ?? null) : null, "filters.{$i}.field");
            if ($k === null) {
                continue;
            }
            $op = $f['op'] ?? 'eq';
            $type = $catalog[$k]['type'];
            if (! in_array($op, self::OPS[$type] ?? [], true)) {
                $errors["filters.{$i}.op"][] = (string) trans('reports.errors.filter_op_invalid', ['field' => $k]);

                continue;
            }
            $value = $f['value'] ?? null;
            if (! $this->validValue($type, (string) $op, $value)) {
                $errors["filters.{$i}.value"][] = (string) trans('reports.errors.filter_value_invalid', ['field' => $k]);

                continue;
            }
            $filters[] = ['field' => $k, 'op' => (string) $op, 'value' => $value];
        }
        if ($fields === [] && $group === [] && $omitted === []) {
            $errors['fields'][] = (string) trans('reports.errors.fields_required');
        }
        $viz = $def['visualization'] ?? 'table';
        if (! in_array($viz, self::VISUALIZATIONS, true)) {
            $errors['visualization'][] = (string) trans('reports.errors.visualization_invalid');
        }
        if ($viz !== 'table' && $group === [] && $errors === []) {
            $errors['visualization'][] = (string) trans('reports.errors.chart_needs_group');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        // Un reporte ajeno del que no queda ningún campo visible no se ejecuta.
        if (! $strict && $fields === [] && $group === []) {
            throw ValidationException::withMessages(['fields' => [(string) trans('reports.errors.nothing_visible')]]);
        }

        return ['definition' => ['source' => $source->key(), 'fields' => $fields, 'filters' => $filters, 'group_by' => $group, 'metrics' => $group === [] ? [] : $metrics,
            'visualization' => (string) $viz], 'omitted' => array_values(array_unique($omitted)), 'sensitive' => array_values(array_unique($sensitive))];
    }

    /**
     * Número de filas (detalle) o grupos que devolvería la definición.
     *
     * @param  array{source: string, fields: array<int, string>, filters: array<int, array{field: string, op: string, value: mixed}>, group_by: array<int, string>, metrics: array<int, array{op: string, field: string|null}>, visualization: string}  $definition
     */
    public function count(array $definition, string $userId, EffectivePermissions $permissions): int
    {
        $q = $this->filtered($definition, $userId, $permissions);
        if ($definition['group_by'] !== []) {
            return (int) DB::query()->fromSub($q->select(array_map(fn (string $g): Expression => DB::raw('r."'.$g.'"'), $definition['group_by']))->distinct(), 'g')->count();
        }

        return $q->count();
    }

    /**
     * Ejecuta la definición normalizada.
     *
     * @param  array{source: string, fields: array<int, string>, filters: array<int, array{field: string, op: string, value: mixed}>, group_by: array<int, string>, metrics: array<int, array{op: string, field: string|null}>, visualization: string}  $definition
     * @return array{columns: array<int, array{key: string, label: string, type: string}>, rows: array<int, array<string, mixed>>, row_count: int, truncated: bool}
     */
    public function execute(array $definition, string $userId, EffectivePermissions $permissions, int $limit): array
    {
        $source = $this->source($definition['source']);
        $catalog = $source->fields($permissions);
        $q = $this->filtered($definition, $userId, $permissions);
        $columns = [];
        if ($definition['group_by'] !== []) {
            $select = [];
            foreach ($definition['group_by'] as $g) {
                $select[] = 'r."'.$g.'"';
                $columns[] = ['key' => $g, 'label' => $this->label($source, $g, $catalog), 'type' => $catalog[$g]['type']];
            }
            foreach ($definition['metrics'] as $m) {
                $alias = $m['op'].($m['field'] === null ? '' : '_'.$m['field']);
                $select[] = ($m['op'] === 'count' ? 'count(*)' : $m['op'].'(r."'.$m['field'].'")').' AS "'.$alias.'"';
                $type = $m['op'] === 'count' ? 'number' : ($m['op'] === 'avg' ? 'number' : $catalog[(string) $m['field']]['type']);
                $columns[] = ['key' => $alias, 'label' => (string) trans('reports.metric_ops.'.$m['op'], ['field' => $m['field'] === null ? '' : $this->label($source, $m['field'], $catalog)]), 'type' => $type];
            }
            $q->selectRaw(implode(', ', $select))->groupByRaw(implode(', ', array_map(fn (string $g): string => 'r."'.$g.'"', $definition['group_by'])))
                ->orderByRaw(implode(', ', array_map(fn (string $g): string => 'r."'.$g.'" NULLS LAST', $definition['group_by'])));
        } else {
            foreach ($definition['fields'] as $f) {
                $columns[] = ['key' => $f, 'label' => $this->label($source, $f, $catalog), 'type' => $catalog[$f]['type']];
            }
            $q->selectRaw(implode(', ', array_map(fn (string $f): string => 'r."'.$f.'"', $definition['fields'])).', r."__e"')
                ->orderByRaw('r."'.$definition['fields'][0].'" NULLS LAST');
        }
        $rows = $q->limit($limit + 1)->get()->all();
        $truncated = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $types = array_column($columns, 'type', 'key');
        $out = [];
        foreach ($rows as $r) {
            $row = [];
            foreach ((array) $r as $k => $v) {
                $row[(string) $k] = $k === '__e' ? $v : self::cast($types[(string) $k] ?? 'text', $v);
            }
            $out[] = $row;
        }

        return ['columns' => $columns, 'rows' => $out, 'row_count' => count($out), 'truncated' => $truncated];
    }

    public function source(string $key): ReportSource
    {
        return $this->sources->get($key) ?? throw ValidationException::withMessages(['source' => [(string) trans('reports.errors.source_invalid')]]);
    }

    /**
     * @param  array<string, array{key: string, type: string, sensitive: bool, permission: string|null, category: string, allowed: bool, custom: bool, label: string|null}>  $catalog
     */
    public function label(ReportSource $source, string $key, array $catalog): string
    {
        if (($catalog[$key]['label'] ?? null) !== null) {
            return (string) $catalog[$key]['label'];
        }
        $t = 'reports.fields.'.$source->key().'.'.$key;
        $v = (string) trans($t);

        return $v === $t ? $key : $v;
    }

    /**
     * @param  array{source: string, fields: array<int, string>, filters: array<int, array{field: string, op: string, value: mixed}>, group_by: array<int, string>, metrics: array<int, array{op: string, field: string|null}>, visualization: string}  $definition
     */
    private function filtered(array $definition, string $userId, EffectivePermissions $permissions): Builder
    {
        $source = $this->source($definition['source']);
        $keys = array_merge($definition['fields'], $definition['group_by'], array_column($definition['filters'], 'field'), array_filter(array_column($definition['metrics'], 'field')));
        $q = DB::query()->fromSub($source->query($userId, $permissions, $keys), 'r');
        foreach ($definition['filters'] as $f) {
            $col = 'r."'.$f['field'].'"';
            $v = $f['value'];
            match ($f['op']) {
                'eq' => $q->whereRaw("{$col} = ?", [self::bind($v)]),
                'neq' => $q->whereRaw("({$col} IS NULL OR {$col} <> ?)", [self::bind($v)]),
                'gt' => $q->whereRaw("{$col} > ?", [self::bind($v)]),
                'gte' => $q->whereRaw("{$col} >= ?", [self::bind($v)]),
                'lt' => $q->whereRaw("{$col} < ?", [self::bind($v)]),
                'lte' => $q->whereRaw("{$col} <= ?", [self::bind($v)]),
                'between' => $q->whereRaw("{$col} BETWEEN ? AND ?", [self::bind(is_array($v) ? $v[0] : null), self::bind(is_array($v) ? $v[1] : null)]),
                'in' => $q->whereIn(DB::raw($col), is_array($v) ? array_map(fn ($x) => (string) $x, $v) : []),
                'contains' => $q->whereRaw("{$col}::text ILIKE ?", ['%'.addcslashes(is_scalar($v) ? (string) $v : '', '%_\\').'%']),
                'is_null' => $q->whereRaw("{$col} IS NULL"),
                default => $q->whereRaw("{$col} IS NOT NULL"),
            };
        }

        return $q;
    }

    private static function bind(mixed $v): mixed
    {
        return is_bool($v) ? ($v ? 'true' : 'false') : (is_scalar($v) ? $v : null);
    }

    private function validValue(string $type, string $op, mixed $value): bool
    {
        if (in_array($op, ['is_null', 'not_null'], true)) {
            return true;
        }
        if ($op === 'in') {
            return is_array($value) && $value !== [] && count($value) <= 50 && array_filter($value, fn ($x): bool => ! is_scalar($x)) === [];
        }
        if ($op === 'between') {
            return is_array($value) && count($value) === 2 && $this->validValue($type, 'eq', $value[0] ?? null) && $this->validValue($type, 'eq', $value[1] ?? null);
        }

        return match ($type) {
            'number', 'money' => is_numeric($value),
            'date' => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4)),
            'boolean' => is_bool($value),
            default => is_scalar($value) && mb_strlen((string) $value) <= 200,
        };
    }

    private static function cast(string $type, mixed $v): mixed
    {
        if ($v === null) {
            return null;
        }

        return match ($type) {
            'number' => is_numeric($v) ? (str_contains((string) $v, '.') ? (float) $v : (int) $v) : $v,
            'money' => (string) $v,
            'boolean' => (bool) $v,
            default => (string) $v,
        };
    }
}
