<?php

namespace App\Modules\Recognitions\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\PermissionResolver;
use Illuminate\Support\Facades\DB;

/**
 * Alcance de reconocimientos: permisos del usuario, relaciones laborales propias, las de su equipo directo (jefe) y
 * el alcance de un permiso sobre una relación laboral (regla 6).
 */
final class RecognitionsAccess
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

    /**
     * Relaciones laborales cuyo jefe vigente es alguna de las propias.
     *
     * @return list<string>
     */
    public function teamEmployments(string $userId, string $asOf): array
    {
        $own = $this->ownEmployments($userId);
        if ($own === []) {
            return [];
        }

        return array_values(DB::table('employment_assignments')->whereIn('manager_employment_id', $own)->whereNull('deleted_at')
            ->where('valid_from', '<=', $asOf)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $asOf))
            ->distinct()->pluck('employment_id')->map(fn ($id): string => (string) $id)->all());
    }

    /** ¿La relación está en el alcance del permiso (o es propia)? */
    public function reaches(string $userId, string $permission, string $employmentId): bool
    {
        if (! $this->has($userId, $permission)) {
            return false;
        }
        if (in_array($employmentId, $this->ownEmployments($userId), true)) {
            return true;
        }
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at')->exists();
        }
        [$sql, $bindings] = $scope;

        return DB::table('employments')->where('id', $employmentId)->whereRaw("id IN ({$sql})", $bindings)->exists();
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

    public function personName(string $employmentId): ?string
    {
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return $p === null ? null : trim($p->first_names.' '.$p->paternal_surname.' '.($p->maternal_surname ?? ''));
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
