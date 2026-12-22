<?php

namespace App\Modules\Timesheets\Http\Controllers;

use App\Modules\Timesheets\Application\ProjectChargeability;
use App\Modules\Timesheets\Domain\ProjectStateMachine;
use App\Modules\Timesheets\Infrastructure\Models\Project;
use App\Modules\Timesheets\Infrastructure\Models\ProjectMember;
use App\Modules\Timesheets\Infrastructure\Models\ProjectTask;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * TSH-1 · Proyectos imputables (esquema Project) con tareas y miembros.
 *
 * - Activar, pausar y cerrar son acciones (regla 3); cerrado no admite nuevas imputaciones.
 * - Solo los miembros vigentes de un proyecto activo le imputan tiempo (RN-TSH-02, ProjectChargeability).
 * - Alcance (regla 6): con alcance de organización se ven todos; si no, los que dirige quien consulta o en los que
 *   participa alguien de su alcance (su equipo, o él mismo).
 * - La tarifa de costo de un miembro (sensible) no viaja: es de TSH-4 con su permiso de costo.
 */
final class ProjectController
{
    private const STATUSES = ['planned', 'active', 'on_hold', 'closed'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ProjectStateMachine $machine,
        private readonly ProjectChargeability $chargeability,
        private readonly DataScope $scope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'string', 'max:60'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $statuses = isset($input['filter']['status']) ? explode(',', (string) $input['filter']['status']) : [];
        if (array_diff($statuses, self::STATUSES) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('timesheets.projects.invalid_filter'));
        }
        $term = trim((string) ($input['q'] ?? ''));
        $query = $this->scoped($request, 'time.projects.view')
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('code', 'ilike', '%'.$term.'%')->orWhere('name', 'ilike', '%'.$term.'%')->orWhere('client_name', 'ilike', '%'.$term.'%')))
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses));
        $total = (clone $query)->count();
        $perPage = (int) ($input['per_page'] ?? 50);
        $page = (int) ($input['page'] ?? 1);
        $rows = $query->orderBy('code')->forPage($page, $perPage)->get();

        return response()->json(['data' => $rows->map(fn (Project $p): array => $this->view($p))->values()->all(), 'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request, true);
        if (Project::query()->where('code', $input['code'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.projects.code_taken'));
        }
        $project = new Project;
        $project->fill($input + ['status' => 'planned'])->save();
        $this->audit->record('timesheets.project.created', 'project', (string) $project->id, null, $this->view($project));

        return response()->json(['data' => $this->view($project->refresh(), true)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($this->find($request, $id, 'time.projects.view'), true)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id, 'time.projects.update');
        $this->assertOpen($project);
        $input = $this->validated($request, false);
        if (isset($input['code']) && Project::query()->where('code', $input['code'])->whereKeyNot($project->id)->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.projects.code_taken'));
        }
        $before = $this->view($project);
        $project->fill($input);
        $this->assertDates($project->starts_on, $project->ends_on);
        $project->save();
        $this->audit->record('timesheets.project.updated', 'project', (string) $project->id, $before, $this->view($project));

        return response()->json(['data' => $this->view($project->refresh(), true)]);
    }

    public function activate(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, ProjectStateMachine::ACTIVATE, 'time.projects.activate');
    }

    public function hold(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, ProjectStateMachine::HOLD, 'time.projects.hold');
    }

    public function close(Request $request, string $id): JsonResponse
    {
        return $this->transition($request, $id, ProjectStateMachine::CLOSE, 'time.projects.close');
    }

    public function addTask(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id, 'time.projects.update');
        $this->assertOpen($project);
        $input = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'name' => ['required', 'string', 'max:160'],
            'billable' => ['sometimes', 'boolean'],
        ]);
        if (ProjectTask::query()->where('project_id', $project->id)->where('code', $input['code'])->exists()) {
            throw new AyniException('duplicate', 409, (string) trans('timesheets.projects.task_code_taken'));
        }
        $task = new ProjectTask;
        $task->fill(['project_id' => $project->id, 'code' => $input['code'], 'name' => $input['name'],
            'is_billable' => (bool) ($input['billable'] ?? $project->is_billable), 'status' => 'active'])->save();
        $this->audit->record('timesheets.project_task.created', 'project_task', (string) $task->id, null, $this->taskView($task));

        return response()->json(['data' => $this->taskView($task->refresh())], 201);
    }

    public function updateTask(Request $request, string $id, string $taskId): JsonResponse
    {
        $project = $this->find($request, $id, 'time.projects.update');
        $this->assertOpen($project);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $taskId) === 1, 404);
        $task = ProjectTask::query()->whereKey($taskId)->where('project_id', $project->id)->first();
        abort_unless($task instanceof ProjectTask, 404);
        $input = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'billable' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'in:active,inactive'],
        ]);
        $before = $this->taskView($task);
        $task->fill(array_filter(['name' => $input['name'] ?? null, 'is_billable' => $input['billable'] ?? null, 'status' => $input['status'] ?? null], fn ($v) => $v !== null))->save();
        $this->audit->record('timesheets.project_task.updated', 'project_task', (string) $task->id, $before, $this->taskView($task));

        return response()->json(['data' => $this->taskView($task->refresh())]);
    }

    public function addMember(Request $request, string $id): JsonResponse
    {
        $project = $this->find($request, $id, 'time.projects.update');
        $this->assertOpen($project);
        $input = $request->validate([
            'employment_id' => ['required', 'uuid'],
            'role' => ['sometimes', 'nullable', 'string', 'max:80'],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $this->assertEmployment((string) $input['employment_id']);
        $this->assertDates($input['starts_on'] ?? null, $input['ends_on'] ?? null);
        if (ProjectMember::query()->where('project_id', $project->id)->where('employment_id', $input['employment_id'])->exists()) {
            throw new AyniException('duplicate', 409, (string) trans('timesheets.projects.member_exists'));
        }
        $member = new ProjectMember;
        $member->fill(['project_id' => $project->id, 'employment_id' => $input['employment_id'], 'role' => $input['role'] ?? null,
            'starts_on' => $input['starts_on'] ?? null, 'ends_on' => $input['ends_on'] ?? null])->save();
        $this->audit->record('timesheets.project_member.added', 'project_member', (string) $member->id, null, $this->memberRow((string) $member->id));

        return response()->json(['data' => $this->memberRow((string) $member->id)], 201);
    }

    public function updateMember(Request $request, string $id, string $memberId): JsonResponse
    {
        $project = $this->find($request, $id, 'time.projects.update');
        $this->assertOpen($project);
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $memberId) === 1, 404);
        $member = ProjectMember::query()->whereKey($memberId)->where('project_id', $project->id)->first();
        abort_unless($member instanceof ProjectMember, 404);
        $input = $request->validate([
            'role' => ['sometimes', 'nullable', 'string', 'max:80'],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);
        $before = $this->memberRow((string) $member->id);
        $member->fill($input);
        $this->assertDates($member->starts_on === null ? null : (string) $member->starts_on, $member->ends_on === null ? null : (string) $member->ends_on);
        $member->save();
        $this->audit->record('timesheets.project_member.updated', 'project_member', (string) $member->id, $before, $this->memberRow((string) $member->id));

        return response()->json(['data' => $this->memberRow((string) $member->id)]);
    }

    /**
     * RN-TSH-02 · Proyectos y tareas a los que quien consulta puede imputar en una fecha.
     */
    public function mine(Request $request): JsonResponse
    {
        $input = $request->validate(['date' => ['sometimes', 'date_format:Y-m-d']]);
        $date = (string) ($input['date'] ?? LocalDate::string());

        return response()->json(['data' => $this->chargeability->chargeable($this->viewerEmployments($request), $date), 'meta' => ['date' => $date]]);
    }

    private function transition(Request $request, string $id, string $action, string $permission): JsonResponse
    {
        $project = $this->find($request, $id, $permission);
        $from = (string) $project->status;
        $project->status = $this->machine->getNextState($from, $action);
        $project->save();
        $this->audit->record('timesheets.project.'.$action, 'project', (string) $project->id, ['status' => $from], ['status' => $project->status]);

        return response()->json(['data' => $this->view($project->refresh(), true)]);
    }

    private function assertOpen(Project $project): void
    {
        if ($project->status === 'closed') {
            throw new AyniException('invalid_transition', 409, (string) trans('timesheets.projects.closed'));
        }
    }

    private function assertDates(?string $from, ?string $to): void
    {
        if ($from !== null && $to !== null && $to < $from) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.projects.invalid_dates'));
        }
    }

    private function assertEmployment(string $employmentId): void
    {
        if (! DB::table('employments')->where('id', $employmentId)->whereIn('status', ['active', 'suspended', 'terminating'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.projects.employment_unknown'));
        }
    }

    /**
     * @return Builder<Project>
     */
    private function scoped(Request $request, string $permission): Builder
    {
        $query = Project::query();
        $user = $request->user();
        if ($user === null) {
            throw new AyniException('unauthenticated', 401);
        }
        $scope = $this->scope->employmentScope((string) $user->getAuthIdentifier(), $permission);
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $own = $this->viewerEmployments($request);
            $query->where(function ($w) use ($sql, $bindings, $own): void {
                $w->whereRaw("projects.manager_employment_id IN ({$sql})", $bindings)
                    ->orWhereRaw("projects.id IN (SELECT pm.project_id FROM project_members pm WHERE pm.employment_id IN ({$sql}))", $bindings)
                    ->orWhereIn('projects.manager_employment_id', $own)
                    ->orWhereIn('projects.id', DB::table('project_members')->whereIn('employment_id', $own)->select('project_id'));
            });
        }

        return $query;
    }

    private function find(Request $request, string $id, string $permission): Project
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $project = $this->scoped($request, $permission)->whereKey($id)->first();
        abort_unless($project instanceof Project, 404);

        return $project;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $input = $request->validate([
            'code' => [$req, 'string', 'max:40'],
            'name' => [$req, 'string', 'max:160'],
            'client_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'legal_entity_id' => ['sometimes', 'nullable', 'uuid'],
            'cost_center_id' => ['sometimes', 'nullable', 'uuid'],
            'manager_employment_id' => ['sometimes', 'nullable', 'uuid'],
            'starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'budget_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'billable' => ['sometimes', 'boolean'],
        ]);
        if ($creating) {
            $this->assertDates($input['starts_on'] ?? null, $input['ends_on'] ?? null);
        }
        if (isset($input['legal_entity_id']) && ! DB::table('legal_entities')->where('id', $input['legal_entity_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.projects.legal_entity_unknown'));
        }
        if (isset($input['cost_center_id']) && ! DB::table('cost_centers')->where('id', $input['cost_center_id'])->whereNull('deleted_at')->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('timesheets.projects.cost_center_unknown'));
        }
        if (isset($input['manager_employment_id'])) {
            $this->assertEmployment((string) $input['manager_employment_id']);
        }
        if (array_key_exists('billable', $input)) {
            $input['is_billable'] = (bool) $input['billable'];
            unset($input['billable']);
        }
        if (isset($input['budget_hours'])) {
            $input['budget_hours'] = (string) $input['budget_hours'];
        }

        return $input;
    }

    /**
     * @return array<string, mixed>
     */
    private function view(Project $p, bool $detail = false): array
    {
        $manager = $p->manager_employment_id === null ? null : DB::table('employments as e')->join('people as pe', 'pe.id', '=', 'e.person_id')
            ->where('e.id', $p->manager_employment_id)->first(['pe.first_names', 'pe.paternal_surname']);
        $row = [
            'id' => (string) $p->id,
            'code' => (string) $p->code,
            'name' => (string) $p->name,
            'client_name' => $p->client_name,
            'legal_entity_id' => $p->legal_entity_id,
            'legal_entity_name' => $p->legal_entity_id === null ? null : DB::table('legal_entities')->where('id', $p->legal_entity_id)->value('legal_name'),
            'cost_center_id' => $p->cost_center_id,
            'cost_center_name' => $p->cost_center_id === null ? null : DB::table('cost_centers')->where('id', $p->cost_center_id)->value('name'),
            'manager_employment_id' => $p->manager_employment_id,
            'manager_name' => $manager === null ? null : trim($manager->first_names.' '.$manager->paternal_surname),
            'starts_on' => $p->starts_on === null ? null : substr((string) $p->starts_on, 0, 10),
            'ends_on' => $p->ends_on === null ? null : substr((string) $p->ends_on, 0, 10),
            'budget_hours' => $p->budget_hours === null ? null : (string) $p->budget_hours,
            'billable' => (bool) $p->is_billable,
            'status' => (string) $p->status,
            'member_count' => ProjectMember::query()->where('project_id', $p->id)->count(),
            'task_count' => ProjectTask::query()->where('project_id', $p->id)->count(),
            'allowed_actions' => $this->machine->allowedActions((string) $p->status),
            'created_at' => $p->created_at === null ? null : CarbonImmutable::parse($p->created_at)->toIso8601String(),
            'updated_at' => $p->updated_at === null ? null : CarbonImmutable::parse($p->updated_at)->toIso8601String(),
        ];
        if ($detail) {
            $row['tasks'] = ProjectTask::query()->where('project_id', $p->id)->orderBy('code')->get()->map(fn (ProjectTask $t): array => $this->taskView($t))->values()->all();
            $row['members'] = array_map(fn (string $id): array => $this->memberRow($id),
                ProjectMember::query()->where('project_id', $p->id)->orderBy('created_at')->pluck('id')->map(fn ($id): string => (string) $id)->all());
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function taskView(ProjectTask $t): array
    {
        return ['id' => (string) $t->id, 'project_id' => (string) $t->project_id, 'code' => (string) $t->code, 'name' => (string) $t->name,
            'billable' => (bool) $t->is_billable, 'status' => (string) $t->status];
    }

    /**
     * @return array<string, mixed>
     */
    private function memberRow(string $id): array
    {
        $m = DB::table('project_members as m')->join('employments as e', 'e.id', '=', 'm.employment_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->where('m.id', $id)->first(['m.id', 'm.project_id', 'm.employment_id', 'm.role', 'm.starts_on', 'm.ends_on', 'e.employee_code', 'p.first_names', 'p.paternal_surname']);
        abort_unless($m !== null, 404);

        return [
            'id' => (string) $m->id,
            'project_id' => (string) $m->project_id,
            'employment_id' => (string) $m->employment_id,
            'employee_code' => $m->employee_code,
            'employee_name' => trim($m->first_names.' '.$m->paternal_surname),
            'role' => $m->role,
            'starts_on' => $m->starts_on === null ? null : (string) $m->starts_on,
            'ends_on' => $m->ends_on === null ? null : (string) $m->ends_on,
        ];
    }

    /**
     * @return list<string>
     */
    private function viewerEmployments(Request $request): array
    {
        $user = $request->user();
        $person = $user === null ? null : DB::table('users')->where('id', $user->getAuthIdentifier())->value('person_id');
        if ($person === null) {
            return [];
        }

        return array_values(DB::table('employments')->where('person_id', $person)->whereIn('status', ['active', 'suspended', 'terminating'])->whereNull('deleted_at')
            ->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }
}
