<?php

namespace App\Modules\Expenses\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\PermissionResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Alcance de gastos y viáticos (regla 6): permisos del usuario, relaciones laborales propias y el alcance de un permiso
 * aplicado en la consulta. Lo propio se suma aparte porque el alcance «equipo» no incluye a la propia persona.
 */
final class ExpensesAccess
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
    public function reaches(string $userId, string $permission, string $employmentId, bool $includeOwn = false): bool
    {
        if (! $this->has($userId, $permission)) {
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

    public static function notFound(): AyniException
    {
        return new AyniException('not_found', 404, (string) trans('errors.not_found'));
    }

    public static function invalid(string $field, string $message): AyniException
    {
        return new AyniException('validation_failed', 422, $message, [['field' => $field, 'rule' => 'invalid', 'message' => $message]]);
    }

    public static function conflict(string $code, string $message): AyniException
    {
        return new AyniException($code, 409, $message);
    }
}
