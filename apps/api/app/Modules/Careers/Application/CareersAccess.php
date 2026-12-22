<?php

namespace App\Modules\Careers\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Alcance de carrera y sucesión (regla 6): quién es el usuario, qué relaciones laborales son suyas y cuáles caen en
 * el alcance de un permiso. El alcance se aplica en la consulta; lo propio se suma aparte porque el alcance «equipo»
 * no incluye a la propia persona.
 */
final class CareersAccess
{
    public function __construct(
        private readonly DataScope $scope,
        private readonly PermissionResolver $permissions,
    ) {}

    public function has(string $userId, string $permission): bool
    {
        return $this->permissions->for($userId)->has($permission);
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
            ->whereNull('deleted_at')->orderBy('hire_date')->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    /** ¿La relación está en el alcance del permiso (o es propia, si se admite)? */
    public function reaches(string $userId, string $permission, ?string $employmentId, bool $includeOwn = false): bool
    {
        if ($employmentId === null || ! $this->has($userId, $permission)) {
            return false;
        }
        if ($includeOwn && in_array($employmentId, $this->ownEmployments($userId), true)) {
            return true;
        }
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at')->exists();
        }
        [$sql, $bindings] = $scope;

        return DB::table('employments')->where('id', $employmentId)->whereRaw("id IN ({$sql})", $bindings)->exists();
    }

    /** Aplica el alcance del permiso a una consulta por su columna de relación laboral (y suma lo propio). */
    public function applyScope(Builder $query, string $userId, string $permission, string $column, bool $includeOwn = false): void
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return;
        }
        [$sql, $bindings] = $scope;
        $own = $includeOwn ? $this->ownEmployments($userId) : [];
        $query->where(function (Builder $q) use ($column, $sql, $bindings, $own): void {
            $q->whereRaw("{$column} IN ({$sql})", $bindings);
            if ($own !== []) {
                $q->orWhereIn($column, $own);
            }
        });
    }

    /** ¿Tiene el permiso con alcance de toda la organización? */
    public function organizationWide(string $userId, string $permission): bool
    {
        return $this->has($userId, $permission) && $this->scope->employmentScope($userId, $permission) === null;
    }

    /** Puesto de catálogo vigente de una relación laboral (el de su asignación o el de su posición). */
    public function currentJobProfile(string $employmentId, ?string $asOf = null): ?string
    {
        $row = $this->assignment($employmentId, $asOf, ['a.job_profile_id', 'p.job_profile_id as position_profile']);
        if ($row === null) {
            return null;
        }
        $profile = $row->job_profile_id ?? $row->position_profile;

        return $profile === null ? null : (string) $profile;
    }

    public function currentUnit(string $employmentId, ?string $asOf = null): ?string
    {
        $row = $this->assignment($employmentId, $asOf, ['a.org_unit_id']);

        return $row === null || $row->org_unit_id === null ? null : (string) $row->org_unit_id;
    }

    /**
     * Titular vigente de una posición (la primera asignación vigente que la ocupa).
     */
    public function incumbentOf(string $positionId): ?string
    {
        $date = LocalDate::string();
        $id = DB::table('employment_assignments as a')->join('employments as e', 'e.id', '=', 'a.employment_id')
            ->where('a.position_id', $positionId)->where('a.valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date))
            ->whereIn('e.status', ['active', 'suspended', 'terminating'])->orderBy('a.valid_from')->value('a.employment_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * Unidad y sus subunidades.
     *
     * @return list<string>
     */
    public function unitTree(string $unitId): array
    {
        $rows = DB::select('WITH RECURSIVE t AS (SELECT id FROM org_units WHERE id = ? UNION SELECT o.id FROM org_units o JOIN t ON o.parent_id = t.id) SELECT id FROM t', [$unitId]);

        return array_values(array_map(fn ($r): string => (string) $r->id, $rows));
    }

    /**
     * Usuarios activos de la persona de una relación laboral.
     *
     * @return list<string>
     */
    public function usersOf(string $employmentId): array
    {
        return array_values(DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')
            ->where('e.id', $employmentId)->where('u.status', 'active')->pluck('u.id')->map(fn ($id): string => (string) $id)->all());
    }

    public function personName(?string $employmentId): ?string
    {
        if ($employmentId === null) {
            return null;
        }
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return $p === null ? null : trim($p->first_names.' '.$p->paternal_surname.' '.($p->maternal_surname ?? ''));
    }

    public function personOf(?string $employmentId): ?string
    {
        $id = $employmentId === null ? null : DB::table('employments')->where('id', $employmentId)->value('person_id');

        return $id === null ? null : (string) $id;
    }

    /**
     * RN-CAR-02 · Regla 7 · Lectura de datos reservados de talento (sucesión, 9-box): queda en el registro de accesos.
     *
     * @param  array<int, string>  $fields
     */
    public function logAccess(string $userId, string $entityType, ?string $entityId, array $fields, ?string $subjectPersonId = null): void
    {
        DB::table('data_access_logs')->insert(['tenant_id' => TenancyScope::requireTenant(), 'user_id' => $userId, 'access_kind' => 'api', 'data_category' => 'other',
            'subject_person_id' => $subjectPersonId, 'entity_type' => $entityType, 'entity_id' => $entityId, 'fields' => '{'.implode(',', $fields).'}',
            'ip' => request()->ip(), 'occurred_at' => now()->format('Y-m-d H:i:s.uP')]);
    }

    public static function notFound(): AyniException
    {
        return new AyniException('not_found', 404, (string) trans('errors.not_found'));
    }

    public static function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function assignment(string $employmentId, ?string $asOf, array $columns): ?\stdClass
    {
        $date = $asOf ?? LocalDate::string();

        return DB::table('employment_assignments as a')->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->where('a.employment_id', $employmentId)->where('a.valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date))
            ->orderByDesc('a.valid_from')->first($columns);
    }
}
