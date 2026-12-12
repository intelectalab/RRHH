<?php

namespace App\Modules\Reports\Application\Sources;

use App\Shared\CustomFields\CustomFieldValues;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * RPT-2 · Fuente de datos del constructor de reportes. Cada módulo publica la suya con sus campos (tipo, permiso de
 * campo si es sensible) y su consulta base; la fuente aplica el alcance del usuario que ejecuta (RN-RPT-02) y el
 * constructor arma filtros, agrupaciones y métricas sobre las claves publicadas, sin escribir consultas.
 * Las fuentes de denuncias, casos disciplinarios y datos médicos no se publican (RN-RPT-06).
 */
abstract class ReportSource
{
    public const TYPES = ['text', 'number', 'date', 'money', 'boolean'];

    abstract public function key(): string;

    abstract public function module(): string;

    /** Permiso para usar la fuente (el del listado de la pantalla). */
    abstract public function permission(): string;

    /**
     * Campos: clave => [tipo, expresión SQL, permiso de campo (sensible) o null, categoría del registro de accesos].
     *
     * @return array<string, array{0: string, 1: string, 2: string|null, 3?: string}>
     */
    abstract protected function columns(): array;

    /** FROM con sus uniones (alias fijos) y condición base. */
    abstract protected function from(): string;

    protected function baseWhere(): string
    {
        return 'true';
    }

    /** Columna de la relación laboral (alcance por persona) o null si la fuente se acota por empresa. */
    protected function employmentColumn(): ?string
    {
        return null;
    }

    /** Columna de la empresa para acotar las fuentes sin relación laboral. */
    protected function legalEntityColumn(): ?string
    {
        return null;
    }

    /** Entidad de campos personalizados (CFG-5) y columna de su id. */
    protected function customEntity(): ?string
    {
        return null;
    }

    protected function customIdColumn(): string
    {
        return 'id';
    }

    /**
     * Campos publicados con su metadato; `allowed` indica si el usuario puede elegirlo (permiso de campo).
     *
     * @return array<string, array{key: string, type: string, sensitive: bool, permission: string|null, category: string, allowed: bool, custom: bool, label: string|null}>
     */
    public function fields(EffectivePermissions $permissions): array
    {
        $out = [];
        foreach ($this->columns() as $key => $c) {
            $out[$key] = ['key' => $key, 'type' => $c[0], 'sensitive' => $c[2] !== null, 'permission' => $c[2],
                'category' => $c[3] ?? 'other', 'allowed' => $c[2] === null || $permissions->has($c[2]), 'custom' => false, 'label' => null];
        }
        foreach ($this->customDefinitions($permissions) as $d) {
            $key = 'custom.'.$d->key;
            $out[$key] = ['key' => $key, 'type' => match ((string) $d->data_type) {
                'number', 'currency', 'percent' => 'number',
                'date' => 'date',
                'checkbox' => 'boolean',
                default => 'text',
            }, 'sensitive' => (bool) $d->is_sensitive, 'permission' => $d->visibility_permission_code, 'category' => 'other', 'allowed' => true, 'custom' => true, 'label' => (string) $d->label];
        }

        return $out;
    }

    /**
     * Consulta base con las claves pedidas como columnas (más __e, la relación laboral, para el alcance de quien recibe
     * un reporte programado) y el alcance del usuario aplicado en el servidor.
     *
     * @param  array<int, string>  $keys
     */
    public function query(string $userId, EffectivePermissions $permissions, array $keys): Builder
    {
        $columns = $this->columns();
        $custom = [];
        foreach ($this->customDefinitions($permissions) as $d) {
            $custom['custom.'.$d->key] = (string) $d->id;
        }
        $select = [];
        foreach (array_unique($keys) as $key) {
            if (isset($columns[$key])) {
                $select[] = $columns[$key][1].' AS "'.$key.'"';
            } elseif (isset($custom[$key])) {
                $select[] = "(SELECT cfv.value #>> '{}' FROM custom_field_values cfv WHERE cfv.custom_field_definition_id = '{$custom[$key]}'::uuid AND cfv.entity_id = {$this->customIdColumn()}) AS \"{$key}\"";
            }
        }
        $employment = $this->employmentColumn();
        $select[] = ($employment ?? 'NULL::uuid').' AS "__e"';
        $q = DB::table(DB::raw($this->from()))->selectRaw(implode(', ', $select))->whereRaw($this->baseWhere());
        $scope = app(DataScope::class);
        if ($employment !== null) {
            $s = $scope->employmentScope($userId, $this->permission());
            if ($s !== null) {
                $q->whereRaw("{$employment} IN ({$s[0]})", $s[1]);
            }
        } elseif ($this->legalEntityColumn() !== null) {
            $ids = $scope->legalEntityIds($userId, $this->permission());
            if ($ids !== null) {
                $q->whereIn(DB::raw($this->legalEntityColumn()), $ids === [] ? ['00000000-0000-0000-0000-000000000000'] : $ids);
            }
        }

        return $q;
    }

    /**
     * @return array<int, \stdClass>
     */
    private function customDefinitions(EffectivePermissions $permissions): array
    {
        $entity = $this->customEntity();

        return $entity === null ? [] : app(CustomFieldValues::class)->visible($entity, $permissions)->all();
    }

    protected static function person(string $alias): string
    {
        return "concat_ws(' ', {$alias}.first_names, {$alias}.paternal_surname, {$alias}.maternal_surname)";
    }
}
