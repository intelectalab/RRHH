<?php

namespace App\Modules\Performance\Application;

use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\PermissionResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Quién puede ver o hacer qué en una campaña de evaluación. El alcance se resuelve en la consulta (SEG-10):
 *  - RRHH y administración, con su permiso y su alcance de relaciones laborales;
 *  - el jefe congelado del evaluado al lanzar (RN-DES-01), para validar pares, ver la red y dar la devolución;
 *  - el evaluado sobre lo propio (proponer pares, ver sus resultados publicados, dar acuse);
 *  - el evaluador sobre las evaluaciones que le tocan.
 */
final class PerformanceAccess
{
    /** @var array<string, array<int, string>> */
    private array $employments = [];

    public function __construct(
        private readonly DataScope $scope,
        private readonly PermissionResolver $resolver,
    ) {}

    /**
     * Relaciones laborales de la persona del usuario.
     *
     * @return array<int, string>
     */
    public function employmentIdsOf(?string $userId): array
    {
        if ($userId === null) {
            return [];
        }

        return $this->employments[$userId] ??= DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')
            ->where('u.id', $userId)->whereNull('e.deleted_at')->pluck('e.id')->map(fn ($v): string => (string) $v)->all();
    }

    public function permissions(string $userId): EffectivePermissions
    {
        return $this->resolver->for($userId);
    }

    public function has(string $userId, string $permission): bool
    {
        return $this->permissions($userId)->has($permission);
    }

    /**
     * ¿La relación laboral está dentro del alcance del permiso del usuario?
     */
    public function inScope(string $userId, string $permission, string $employmentId): bool
    {
        if (! $this->has($userId, $permission)) {
            return false;
        }
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            // Toda la organización: basta con que la relación laboral sea de ella (RLS).
            return DB::table('employments')->where('id', $employmentId)->whereNull('deleted_at')->exists();
        }
        [$sql, $bindings] = $scope;

        return DB::table('employments')->where('id', $employmentId)->whereRaw("id IN ({$sql})", $bindings)->exists();
    }

    /**
     * Aplica el alcance de un permiso a una consulta sobre una columna de relación laboral.
     *
     * @param  Builder  $query
     */
    public function applyScope($query, string $userId, string $permission, string $column): void
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $query->whereRaw("{$column} IN ({$sql})", $bindings);
        }
    }

    /**
     * SQL (con sus valores) de las relaciones laborales del alcance del permiso; null si es toda la organización.
     *
     * @return array{0: string, 1: array<int, mixed>}|null
     */
    public function scopeSql(string $userId, string $permission): ?array
    {
        return $this->scope->employmentScope($userId, $permission);
    }

    public function isManagerOf(?string $userId, \stdClass $participant): bool
    {
        return $participant->manager_employment_id !== null && in_array((string) $participant->manager_employment_id, $this->employmentIdsOf($userId), true);
    }

    public function isEvaluee(?string $userId, \stdClass $participant): bool
    {
        return in_array((string) $participant->employment_id, $this->employmentIdsOf($userId), true);
    }

    /** RRHH que administra la campaña para esta persona. */
    public function administers(?string $userId, \stdClass $participant): bool
    {
        return $userId !== null && $this->inScope($userId, 'performance.cycles.update', (string) $participant->employment_id);
    }

    /** Quien puede ver resultados ajenos (campo sensible) de esta persona. */
    public function seesResults(?string $userId, \stdClass $participant): bool
    {
        return $userId !== null && $this->inScope($userId, 'performance.reviews.results.view', (string) $participant->employment_id);
    }

    /**
     * Jefe (relación laboral) de una relación laboral a una fecha, con la misma regla que la línea de reporte vigente
     * (SEG-10): el jefe indicado en la asignación o, si no, quien ocupa la posición a la que reporta su posición.
     *
     * @return array{manager: string|null, since: string|null}
     */
    public function managerAt(string $employmentId, string $date): array
    {
        $a = DB::table('employment_assignments as a')->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->where('a.employment_id', $employmentId)->whereNull('a.deleted_at')->where('a.valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date))
            ->orderByDesc('a.valid_from')->first(['a.manager_employment_id', 'p.reports_to_position_id']);
        if ($a === null) {
            return ['manager' => null, 'since' => null];
        }
        $manager = $a->manager_employment_id;
        if ($manager === null && $a->reports_to_position_id !== null) {
            $manager = DB::table('employment_assignments')->where('position_id', $a->reports_to_position_id)->whereNull('deleted_at')
                ->where('valid_from', '<=', $date)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))->value('employment_id');
        }
        if ($manager === null) {
            return ['manager' => null, 'since' => null];
        }
        // Desde cuándo lo tiene como jefe: el inicio del tramo continuo de asignaciones con ese mismo jefe.
        $since = null;
        $rows = DB::table('employment_assignments')->where('employment_id', $employmentId)->whereNull('deleted_at')->where('valid_from', '<=', $date)
            ->orderByDesc('valid_from')->get(['valid_from', 'manager_employment_id']);
        foreach ($rows as $r) {
            if ($r->manager_employment_id !== null && (string) $r->manager_employment_id !== (string) $manager) {
                break;
            }
            $since = (string) $r->valid_from;
        }

        return ['manager' => (string) $manager, 'since' => $since];
    }

    /**
     * Jefe anterior (distinto del actual) dentro del periodo evaluado, si lo hubo.
     */
    public function previousManager(string $employmentId, string $currentManager, string $periodStart, string $before): ?string
    {
        $v = DB::table('employment_assignments')->where('employment_id', $employmentId)->whereNull('deleted_at')
            ->whereNotNull('manager_employment_id')->where('manager_employment_id', '!=', $currentManager)
            ->where('valid_from', '<', $before)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $periodStart))
            ->orderByDesc('valid_from')->value('manager_employment_id');

        return $v === null ? null : (string) $v;
    }

    /** Usuario de una relación laboral (para avisos y bandeja). */
    public function userOf(?string $employmentId): ?string
    {
        if ($employmentId === null) {
            return null;
        }
        $v = DB::table('employments as e')->join('users as u', 'u.person_id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->whereNull('u.deleted_at')->value('u.id');

        return $v === null ? null : (string) $v;
    }

    public function nameOf(?string $employmentId): ?string
    {
        if ($employmentId === null) {
            return null;
        }
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return $p === null ? null : trim($p->first_names.' '.$p->paternal_surname.' '.($p->maternal_surname ?? ''));
    }
}
