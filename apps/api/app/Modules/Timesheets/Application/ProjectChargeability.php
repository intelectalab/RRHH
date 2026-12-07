<?php

namespace App\Modules\Timesheets\Application;

use App\Shared\Exceptions\AyniException;
use Illuminate\Support\Facades\DB;

/**
 * TSH-1 · RN-TSH-02 · ¿Puede esta persona imputar tiempo a este proyecto (y tarea) en esta fecha?
 *
 * - Solo los miembros del proyecto, dentro de sus fechas de participación.
 * - Solo proyectos activos y dentro de sus fechas: uno cerrado (o en pausa, o planificado) no admite imputaciones nuevas.
 * - Solo tareas activas del mismo proyecto.
 * Lo usan la hoja de tiempo (TSH-2) y la lista «mis proyectos» del portal.
 */
final class ProjectChargeability
{
    public function assert(string $employmentId, string $projectId, ?string $taskId, string $date): void
    {
        $reason = $this->reason($employmentId, $projectId, $taskId, $date);
        if ($reason !== null) {
            throw new AyniException($reason, 422, (string) trans('timesheets.projects.'.$reason));
        }
    }

    /** Motivo por el que no se puede imputar (código), o null si se puede. */
    public function reason(string $employmentId, string $projectId, ?string $taskId, string $date): ?string
    {
        $project = DB::table('projects')->where('id', $projectId)->whereNull('deleted_at')->first(['status', 'starts_on', 'ends_on']);
        if ($project === null) {
            return 'project_unknown';
        }
        if ($project->status !== 'active' || ($project->starts_on !== null && $date < $project->starts_on) || ($project->ends_on !== null && $date > $project->ends_on)) {
            return 'project_not_chargeable';
        }
        $member = DB::table('project_members')->where('project_id', $projectId)->where('employment_id', $employmentId)
            ->where(fn ($q) => $q->whereNull('starts_on')->orWhere('starts_on', '<=', $date))
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $date))->exists();
        if (! $member) {
            return 'not_project_member';
        }
        if ($taskId !== null && ! DB::table('project_tasks')->where('id', $taskId)->where('project_id', $projectId)->where('status', 'active')->whereNull('deleted_at')->exists()) {
            return 'task_not_chargeable';
        }

        return null;
    }

    /**
     * Proyectos y tareas a los que la persona puede imputar en la fecha.
     *
     * @param  list<string>  $employmentIds
     * @return list<array{id: string, code: string, name: string, billable: bool, employment_id: string, tasks: list<array{id: string, code: string, name: string, billable: bool}>}>
     */
    public function chargeable(array $employmentIds, string $date): array
    {
        if ($employmentIds === []) {
            return [];
        }
        $rows = DB::table('project_members as m')->join('projects as p', 'p.id', '=', 'm.project_id')
            ->whereIn('m.employment_id', $employmentIds)->where('p.status', 'active')->whereNull('p.deleted_at')
            ->where(fn ($q) => $q->whereNull('p.starts_on')->orWhere('p.starts_on', '<=', $date))
            ->where(fn ($q) => $q->whereNull('p.ends_on')->orWhere('p.ends_on', '>=', $date))
            ->where(fn ($q) => $q->whereNull('m.starts_on')->orWhere('m.starts_on', '<=', $date))
            ->where(fn ($q) => $q->whereNull('m.ends_on')->orWhere('m.ends_on', '>=', $date))
            ->orderBy('p.code')->get(['p.id', 'p.code', 'p.name', 'p.is_billable', 'm.employment_id']);
        $tasks = DB::table('project_tasks')->whereIn('project_id', $rows->pluck('id'))->where('status', 'active')->whereNull('deleted_at')
            ->orderBy('code')->get(['id', 'project_id', 'code', 'name', 'is_billable'])->groupBy('project_id');

        return array_values($rows->map(fn ($r): array => [
            'id' => (string) $r->id,
            'code' => (string) $r->code,
            'name' => (string) $r->name,
            'billable' => (bool) $r->is_billable,
            'employment_id' => (string) $r->employment_id,
            'tasks' => array_values(($tasks[$r->id] ?? collect())->map(fn ($t): array => ['id' => (string) $t->id, 'code' => (string) $t->code, 'name' => (string) $t->name, 'billable' => (bool) $t->is_billable])->all()),
        ])->all());
    }
}
