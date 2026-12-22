<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Permissions\DataScope;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Alcance de reclutamiento en la consulta (regla 6): empresa por DataScope y, para quien solo tiene el permiso sobre
 * «lo asignado» (el jefe solicitante, docs/07 «○»), únicamente las vacantes donde es responsable, reclutador o parte
 * del equipo de selección. Fuera de alcance, 404.
 */
final class RecruitingScope
{
    public function __construct(private readonly DataScope $scope) {}

    /**
     * Aplica el alcance a una consulta con la vacante en `$alias` (job_requisitions).
     */
    public function apply(Builder $q, Request $request, string $permission, string $alias = 'r'): Builder
    {
        $this->scope->applyLegalEntity($q, $request, $permission, $alias.'.legal_entity_id');
        $userId = (string) $request->user()?->getAuthIdentifier();
        if ($this->assignedOnly($userId, $permission)) {
            $q->where(fn (Builder $w) => $w->where($alias.'.hiring_manager_user_id', $userId)->orWhere($alias.'.recruiter_user_id', $userId)
                ->orWhereRaw('COALESCE('.$alias.'.selection_team, \'[]\'::jsonb) @> ?::jsonb', [json_encode([$userId])]));
        }

        return $q;
    }

    /** ¿El usuario tiene el permiso solo sobre lo propio o lo asignado? */
    public function assignedOnly(string $userId, string $permission): bool
    {
        $today = LocalDate::string();
        $scopes = DB::table('user_roles as ur')
            ->join('role_permissions as rp', fn ($j) => $j->on('rp.role_id', '=', 'ur.role_id')->on('rp.tenant_id', '=', 'ur.tenant_id'))
            ->join('roles as r', fn ($j) => $j->on('r.id', '=', 'ur.role_id')->on('r.tenant_id', '=', 'ur.tenant_id'))
            ->where('ur.user_id', $userId)->where('rp.permission_code', $permission)->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->whereNull('ur.valid_from')->orWhere('ur.valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', $today))
            ->pluck(DB::raw('COALESCE(ur.scope_override, rp.scope) AS scope'))->map(fn ($s) => (string) $s)->all();

        return $scopes !== [] && array_diff($scopes, ['own', 'assigned', 'team']) === [];
    }

    /** 404 si la vacante está fuera del alcance. */
    public function assertRequisition(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('job_requisitions AS r')->where('r.id', $id)->whereNull('r.deleted_at');
        abort_unless($this->apply($q, $request, $permission)->exists(), 404);
    }

    /** 404 si la postulación está fuera del alcance. */
    public function assertApplication(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $q = DB::table('applications AS a')->join('job_requisitions AS r', 'r.id', '=', 'a.job_requisition_id')->where('a.id', $id)->whereNull('a.deleted_at');
        abort_unless($this->apply($q, $request, $permission)->exists(), 404);
    }

    /**
     * 404 si el candidato no tiene ninguna postulación dentro del alcance (salvo que el usuario vea toda la base:
     * sin restricción de «asignado», un candidato sin postulaciones también se ve).
     */
    public function assertCandidate(Request $request, string $id, string $permission): void
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        abort_unless(DB::table('candidates')->where('id', $id)->whereNull('deleted_at')->exists(), 404);
        $userId = (string) $request->user()?->getAuthIdentifier();
        if (! $this->assignedOnly($userId, $permission)) {
            return;
        }
        $q = DB::table('applications AS a')->join('job_requisitions AS r', 'r.id', '=', 'a.job_requisition_id')->where('a.candidate_id', $id)->whereNull('a.deleted_at');
        abort_unless($this->apply($q, $request, $permission)->exists(), 404);
    }
}
