<?php

namespace App\Modules\Recruiting\Application;

use App\Shared\Time\LocalDate;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Alcance de reclutamiento para quien solo ve «lo propio o lo asignado» (○ en la matriz: el jefe de área en
 * entrevistas y evaluaciones). Además del filtro por empresa, ese usuario solo ve las entrevistas donde participa y
 * las de las vacantes donde es el jefe que contrata o integra el equipo de selección.
 */
final class InterviewScope
{
    /** @var array<string, bool> */
    private array $memo = [];

    /** true si el usuario tiene el permiso solo con alcance propio, de equipo o asignado (no por empresa u organización). */
    public function onlyAssigned(string $userId, string $permission): bool
    {
        $key = $userId.'|'.$permission;
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }
        $today = LocalDate::string();
        $scopes = DB::table('user_roles as ur')
            ->join('role_permissions as rp', fn ($j) => $j->on('rp.role_id', '=', 'ur.role_id')->on('rp.tenant_id', '=', 'ur.tenant_id'))
            ->join('roles as r', fn ($j) => $j->on('r.id', '=', 'ur.role_id')->on('r.tenant_id', '=', 'ur.tenant_id'))
            ->where('ur.user_id', $userId)->where('rp.permission_code', $permission)->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->whereNull('ur.valid_from')->orWhere('ur.valid_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('ur.valid_to')->orWhere('ur.valid_to', '>=', $today))
            ->selectRaw('COALESCE(ur.scope_override, rp.scope) AS grant_scope')->pluck('grant_scope')->map(fn ($s) => (string) $s)->all();

        return $this->memo[$key] = $scopes !== [] && array_diff($scopes, ['org_unit', 'team', 'own', 'assigned']) === [];
    }

    /**
     * Ids de las entrevistas que ve un usuario de alcance asignado: participa en ellas o la vacante es suya.
     *
     * @return Builder
     */
    public function assignedInterviews(string $userId)
    {
        return DB::table('interviews as ai')
            ->join('applications as aa', 'aa.id', '=', 'ai.application_id')
            ->join('job_requisitions as ar', 'ar.id', '=', 'aa.job_requisition_id')
            ->where(fn ($w) => $w->whereExists(fn ($e) => $e->from('interview_participants as ap')->whereColumn('ap.interview_id', 'ai.id')->where('ap.user_id', $userId))
                ->orWhere('ar.hiring_manager_user_id', $userId)
                ->orWhereRaw('ar.selection_team @> ?::jsonb', [json_encode([$userId])]))
            ->select('ai.id');
    }
}
