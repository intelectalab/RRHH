<?php

namespace App\Modules\Compensation\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\ModuleNotEnabledException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Alcance y permisos del módulo de compensaciones (reglas 6 y 10): quién es el usuario, qué relaciones laborales
 * alcanza con un permiso (el alcance se aplica en la consulta) y cuáles son las suyas.
 */
final class CompensationAccess
{
    public const MODULE = 'compensation';

    public function __construct(
        private readonly DataScope $scope,
        private readonly PermissionResolver $permissions,
        private readonly ModuleGate $modules,
    ) {}

    public function userId(Request $request): string
    {
        $user = $request->user();
        if ($user === null) {
            throw new AyniException('unauthenticated', 401);
        }

        return (string) $user->getAuthIdentifier();
    }

    public function permissions(string $userId): EffectivePermissions
    {
        return $this->permissions->for($userId);
    }

    public function has(string $userId, string $permission): bool
    {
        return $this->permissions->for($userId)->has($permission);
    }

    /** Las rutas propias (/me) no llevan permiso de recurso: el módulo se valida aquí (regla 10). */
    public function requireModule(): void
    {
        if ($this->modules->accessTo(self::MODULE) === ModuleGate::NONE) {
            throw new ModuleNotEnabledException(self::MODULE);
        }
    }

    /** 404 si la relación no existe o no está en el alcance del permiso (no se revela su existencia). */
    public function requireEmployment(string $userId, string $permission, string $employmentId): \stdClass
    {
        $q = DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at');
        $this->applyScope($q, $userId, $permission, 'id');
        $row = $q->first(['id', 'person_id', 'legal_entity_id', 'status', 'hire_date']);
        if ($row === null) {
            throw new AyniException('not_found', 404, (string) trans('compensation.not_found'));
        }

        return $row;
    }

    /** Restringe $column (id de relación laboral) al alcance del permiso. */
    public function applyScope(Builder $query, string $userId, string $permission, string $column = 'employment_id'): void
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $query->whereRaw("{$column} IN ({$sql})", $bindings);
        }
    }

    public function organizationWide(string $userId, string $permission): bool
    {
        return $this->scope->employmentScope($userId, $permission) === null;
    }

    /**
     * Relaciones laborales de la propia persona (activas o en curso de cese).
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

    public function personOfEmployment(string $employmentId): ?string
    {
        $p = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return $p === null ? null : (string) $p;
    }

    /**
     * Registro de accesos a un dato sensible leído fuera de un esquema del contrato (regla 7).
     *
     * @param  list<string>  $fields
     */
    public function logAccess(string $userId, string $entityType, ?string $entityId, ?string $personId, array $fields, string $category = 'salary'): void
    {
        DB::table('data_access_logs')->insert([
            'tenant_id' => TenancyScope::requireTenant(),
            'user_id' => $userId,
            'access_kind' => 'api',
            'data_category' => $category,
            'subject_person_id' => $personId,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'fields' => '{'.implode(',', $fields).'}',
            'ip' => request()->ip(),
            'occurred_at' => now()->format('Y-m-d H:i:s.uP'),
        ]);
    }
}
