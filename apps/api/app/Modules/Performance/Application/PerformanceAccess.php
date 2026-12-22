<?php

namespace App\Modules\Performance\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Time\LocalDate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Alcance de objetivos y competencias (regla 6): quién es el usuario, qué relaciones laborales son suyas y cuáles
 * están en el alcance de un permiso. El alcance «equipo» de DataScope no incluye las propias: aquí se suman.
 */
final class PerformanceAccess
{
    public function __construct(
        private readonly DataScope $scope,
        private readonly PermissionResolver $permissions,
    ) {}

    public function userId(Request $request): string
    {
        $user = $request->user();
        if ($user === null) {
            throw new AyniException('unauthenticated', 401);
        }

        return (string) $user->getAuthIdentifier();
    }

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

    /**
     * Subconsulta de relaciones en el alcance del permiso, o null si es de toda la organización.
     *
     * @return array{0: string, 1: array<int, mixed>}|null
     */
    public function scope(string $userId, string $permission): ?array
    {
        return $this->scope->employmentScope($userId, $permission);
    }

    /** ¿La relación está en el alcance del permiso o es propia? */
    public function reaches(string $userId, string $permission, ?string $employmentId, bool $includeOwn = true): bool
    {
        if (! $this->has($userId, $permission)) {
            return false;
        }
        $scope = $this->scope($userId, $permission);
        if ($scope === null) {
            return true;
        }
        if ($employmentId === null) {
            return false;
        }
        if ($includeOwn && in_array($employmentId, $this->ownEmployments($userId), true)) {
            return true;
        }
        [$sql, $bindings] = $scope;

        return DB::table('employments')->where('id', $employmentId)->whereRaw("id IN ({$sql})", $bindings)->exists();
    }

    /** ¿Tiene alcance de toda la organización para el permiso? */
    public function organizationWide(string $userId, string $permission): bool
    {
        return $this->has($userId, $permission) && $this->scope($userId, $permission) === null;
    }

    /** Unidad organizativa vigente de una relación laboral. */
    public function currentUnit(string $employmentId, ?string $asOf = null): ?string
    {
        $date = $asOf ?? LocalDate::string();
        $unit = DB::table('employment_assignments')->where('employment_id', $employmentId)
            ->where('valid_from', '<=', $date)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))
            ->orderByDesc('valid_from')->value('org_unit_id');

        return $unit === null ? null : (string) $unit;
    }

    /** Puesto de catálogo vigente de una relación laboral. */
    public function currentJobProfile(string $employmentId, ?string $asOf = null): ?string
    {
        $date = $asOf ?? LocalDate::string();
        $row = DB::table('employment_assignments as a')->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->where('a.employment_id', $employmentId)->where('a.valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date))
            ->orderByDesc('a.valid_from')->first(['a.job_profile_id', 'p.job_profile_id as position_profile']);
        if ($row === null) {
            return null;
        }
        $profile = $row->job_profile_id ?? $row->position_profile;

        return $profile === null ? null : (string) $profile;
    }

    /**
     * Jefe directo vigente (usuario) de una relación laboral: el de su asignación o el de su posición superior.
     *
     * @return list<string>
     */
    public function managerUsers(string $employmentId): array
    {
        $date = LocalDate::string();
        $a = DB::table('employment_assignments as a')->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->where('a.employment_id', $employmentId)->where('a.valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date))
            ->orderByDesc('a.valid_from')->first(['a.manager_employment_id', 'p.reports_to_position_id']);
        if ($a === null) {
            return [];
        }
        $manager = $a->manager_employment_id;
        if ($manager === null && $a->reports_to_position_id !== null) {
            $manager = DB::table('employment_assignments')->where('position_id', $a->reports_to_position_id)
                ->where('valid_from', '<=', $date)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $date))
                ->value('employment_id');
        }
        if ($manager === null) {
            return [];
        }

        return array_values(DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')
            ->where('e.id', $manager)->where('u.status', 'active')->pluck('u.id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * Usuarios de la propia persona de una relación laboral.
     *
     * @return list<string>
     */
    public function ownerUsers(string $employmentId): array
    {
        return array_values(DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')
            ->where('e.id', $employmentId)->where('u.status', 'active')->pluck('u.id')->map(fn ($id): string => (string) $id)->all());
    }

    /** Nombre visible de la persona de una relación laboral. */
    public function personName(?string $employmentId): ?string
    {
        if ($employmentId === null) {
            return null;
        }
        $p = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $employmentId)
            ->first(['p.first_names', 'p.paternal_surname', 'p.maternal_surname']);

        return $p === null ? null : trim($p->first_names.' '.$p->paternal_surname.' '.($p->maternal_surname ?? ''));
    }
}
