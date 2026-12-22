<?php

namespace App\Modules\Surveys\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Alcance del módulo de encuestas (regla 6): quién es el usuario, cuáles son sus relaciones laborales y qué unidades
 * caen en el alcance de un permiso. Los jefes ven resultados y planes solo de las unidades de su equipo; RRHH, de toda
 * la organización. El alcance se aplica en la consulta.
 */
final class SurveyAccess
{
    public function __construct(
        private readonly DataScope $scope,
        private readonly PermissionResolver $permissions,
    ) {}

    public function has(string $userId, string $permission): bool
    {
        return $this->permissions->for($userId)->has($permission);
    }

    /** ¿Tiene el permiso con alcance de toda la organización? */
    public function organizationWide(string $userId, string $permission): bool
    {
        return $this->has($userId, $permission) && $this->scope->employmentScope($userId, $permission) === null;
    }

    /**
     * Relaciones laborales vigentes de la propia persona.
     *
     * @return list<string>
     */
    public function ownEmployments(string $userId): array
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            return [];
        }

        return array_values(DB::table('employments')->where('person_id', $person)->whereIn('status', ['active', 'suspended', 'terminating'])
            ->whereNull('deleted_at')->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * Unidades en el alcance del permiso (null = todas): las unidades vigentes de las relaciones laborales que el
     * permiso alcanza.
     *
     * @return list<string>|null
     */
    public function units(string $userId, string $permission): ?array
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return null;
        }
        [$sql, $bindings] = $scope;
        $today = LocalDate::string();

        return array_values(DB::table('employment_assignments as a')
            ->whereRaw("a.employment_id IN ({$sql})", $bindings)
            ->where('a.valid_from', '<=', $today)->where(fn ($w) => $w->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $today))
            ->whereNull('a.deleted_at')->distinct()->pluck('a.org_unit_id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * La unidad y todas sus descendientes.
     *
     * @return list<string>
     */
    public function withDescendants(string $unitId): array
    {
        $rows = DB::select('WITH RECURSIVE t AS (SELECT id FROM org_units WHERE id = ? UNION ALL SELECT u.id FROM org_units u JOIN t ON u.parent_id = t.id) SELECT id FROM t', [$unitId]);

        return array_values(array_map(fn (\stdClass $r): string => (string) $r->id, $rows));
    }

    public static function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }

    public static function notFound(): AyniException
    {
        return new AyniException('not_found', 404, (string) trans('surveys.not_found'));
    }

    public static function isUuid(mixed $v): bool
    {
        return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1;
    }

    /**
     * Decimal exacto leído de la base (numeric de Postgres) para bcmath; lo que no es número cuenta como cero.
     *
     * @return numeric-string
     */
    public static function decimal(mixed $v): string
    {
        $s = is_scalar($v) ? (string) $v : '';

        return is_numeric($s) ? $s : '0';
    }
}
