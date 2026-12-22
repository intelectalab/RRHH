<?php

namespace App\Modules\Privacy\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * Alcance del módulo de privacidad: permisos del usuario, empresas y personas que alcanza un permiso (regla 6).
 */
final class PrivacyAccess
{
    public function __construct(private readonly DataScope $scope, private readonly PermissionResolver $permissions) {}

    public function has(string $userId, string $permission): bool
    {
        return $this->permissions->for($userId)->has($permission);
    }

    /**
     * Empresas al alcance del permiso (todas las de la organización si el alcance es de organización).
     *
     * @return list<string>
     */
    public function entities(string $userId, string $permission): array
    {
        $ids = $this->scope->legalEntityIds($userId, $permission);
        $q = DB::table('legal_entities')->whereNull('deleted_at');
        if ($ids !== null) {
            $q->whereIn('id', $ids === [] ? ['00000000-0000-0000-0000-000000000000'] : $ids);
        }

        return array_values($q->orderBy('legal_name')->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    public function reachesEntity(string $userId, string $permission, string $entityId): bool
    {
        return $this->has($userId, $permission) && in_array($entityId, $this->entities($userId, $permission), true);
    }

    /**
     * Todas las relaciones laborales están al alcance del permiso (sede, unidad, equipo o propio).
     *
     * @param  list<string>  $employmentIds
     */
    public function reachesEmployments(string $userId, string $permission, array $employmentIds): bool
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return true;
        }
        [$sql, $bindings] = $scope;
        $inScope = DB::table('employments')->whereIn('id', $employmentIds)->whereRaw("id IN ({$sql})", $bindings)->count();

        return $inScope === count($employmentIds);
    }

    /**
     * Usuarios activos que tienen un permiso por alguno de sus roles vigentes.
     *
     * @return list<string>
     */
    public function usersWith(string $permission): array
    {
        $today = LocalDate::string();

        return array_values(DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->whereNull('r.deleted_at')
            ->join('role_permissions as rp', 'rp.role_id', '=', 'ur.role_id')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('rp.permission_code', $permission)->where('u.status', 'active')->whereNull('u.deleted_at')
            ->where(fn ($q) => $q->whereNull('ur.valid_from')->orWhere('ur.valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', $today))
            ->distinct()->pluck('u.id')->map(fn ($id): string => (string) $id)->all());
    }

    /** El permiso alcanza a toda la organización (no solo a lo propio, al equipo o a una unidad). */
    public function orgWide(string $userId, string $permission): bool
    {
        return $this->has($userId, $permission) && $this->scope->employmentScope($userId, $permission) === null;
    }

    /**
     * Personas al alcance del permiso; null = todas (alcance de organización).
     *
     * @return list<string>|null
     */
    public function personIds(string $userId, string $permission): ?array
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return null;
        }
        [$sql, $bindings] = $scope;

        return array_values(DB::table('employments')->whereRaw("id IN ({$sql})", $bindings)->distinct()->pluck('person_id')
            ->map(fn ($id): string => (string) $id)->all());
    }

    public function reachesPerson(string $userId, string $permission, string $personId): bool
    {
        $ids = $this->personIds($userId, $permission);

        return $ids === null || in_array($personId, $ids, true);
    }

    public static function notFound(): AyniException
    {
        return new AyniException('not_found', 404, (string) trans('errors.not_found'));
    }

    public static function invalid(string $field, string $message, string $code = 'validation_failed'): AyniException
    {
        return new AyniException($code, 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }

    public static function conflict(string $code, string $message): AyniException
    {
        return new AyniException($code, 409, $message);
    }
}
