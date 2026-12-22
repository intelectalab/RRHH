<?php

namespace App\Modules\Learning\Application;

use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\PermissionResolver;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Alcance del aprendizaje (regla 6): quién consulta, sus relaciones laborales y qué relaciones están en el alcance de
 * un permiso. El alcance se aplica en la consulta; lo propio siempre se suma (el colaborador ve sus cursos).
 */
final class LearningAccess
{
    public const ACTIVE = ['active', 'suspended', 'terminating'];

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
     * @return list<string>
     */
    public function ownEmployments(string $userId): array
    {
        $person = DB::table('users')->where('id', $userId)->value('person_id');
        if ($person === null) {
            return [];
        }

        return array_values(DB::table('employments')->where('person_id', $person)->whereIn('status', self::ACTIVE)
            ->whereNull('deleted_at')->orderBy('hire_date')->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    /**
     * Restringe la consulta a las relaciones del alcance del permiso, más las propias.
     */
    public function restrict(Builder $query, string $userId, string $permission, string $column): Builder
    {
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return $query;
        }
        [$sql, $bindings] = $scope;
        $own = $this->ownEmployments($userId);

        return $query->where(function ($w) use ($column, $sql, $bindings, $own): void {
            $w->whereRaw("{$column} IN ({$sql})", $bindings)->orWhereIn($column, $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own);
        });
    }

    public function reaches(string $userId, string $permission, string $employmentId): bool
    {
        if (in_array($employmentId, $this->ownEmployments($userId), true)) {
            return true;
        }
        $scope = $this->scope->employmentScope($userId, $permission);
        if ($scope === null) {
            return true;
        }
        [$sql, $bindings] = $scope;

        return DB::selectOne("SELECT 1 AS ok WHERE ?::uuid IN ({$sql})", array_merge([$employmentId], $bindings)) !== null;
    }

    /**
     * Asignación vigente de una relación laboral (unidad, puesto, sede, jefe y empresa).
     *
     * @return array{org_unit_id: ?string, job_profile_id: ?string, site_id: ?string, manager_employment_id: ?string, legal_entity_id: ?string}
     */
    public function assignment(string $employmentId, ?string $asOf = null): array
    {
        $date = $asOf ?? LocalDate::string();
        $row = DB::table('employments as e')
            ->leftJoin('employment_assignments as a', function ($j) use ($date): void {
                $j->on('a.employment_id', '=', 'e.id')->where('a.valid_from', '<=', $date)
                    ->where(fn ($q) => $q->whereNull('a.valid_to')->orWhere('a.valid_to', '>=', $date));
            })
            ->leftJoin('positions as p', 'p.id', '=', 'a.position_id')
            ->where('e.id', $employmentId)->orderByDesc('a.valid_from')
            ->first(['a.org_unit_id', 'a.job_profile_id', 'p.job_profile_id as position_profile', 'a.site_id', 'a.manager_employment_id', 'e.legal_entity_id']);
        if ($row === null) {
            return ['org_unit_id' => null, 'job_profile_id' => null, 'site_id' => null, 'manager_employment_id' => null, 'legal_entity_id' => null];
        }
        $profile = $row->job_profile_id ?? $row->position_profile;

        return [
            'org_unit_id' => $row->org_unit_id === null ? null : (string) $row->org_unit_id,
            'job_profile_id' => $profile === null ? null : (string) $profile,
            'site_id' => $row->site_id === null ? null : (string) $row->site_id,
            'manager_employment_id' => $row->manager_employment_id === null ? null : (string) $row->manager_employment_id,
            'legal_entity_id' => $row->legal_entity_id === null ? null : (string) $row->legal_entity_id,
        ];
    }

    /** Usuario activo de una relación laboral (para avisos). */
    public function userOf(?string $employmentId): ?string
    {
        if ($employmentId === null) {
            return null;
        }
        $id = DB::table('users as u')->join('employments as e', 'e.person_id', '=', 'u.person_id')
            ->where('e.id', $employmentId)->where('u.status', 'active')->value('u.id');

        return $id === null ? null : (string) $id;
    }

    /** Usuario del jefe vigente. */
    public function managerUserOf(string $employmentId): ?string
    {
        return $this->userOf($this->assignment($employmentId)['manager_employment_id']);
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
}
