<?php

namespace App\Modules\Timesheets\Http\Controllers;

use App\Modules\Timesheets\Application\ProjectCosting;
use App\Modules\Timesheets\Application\Timesheets;
use App\Modules\Timesheets\Domain\TimesheetStateMachine;
use App\Modules\Timesheets\Infrastructure\Models\Timesheet;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Permissions\EffectivePermissions;
use App\Shared\Permissions\SensitiveFields;
use App\Shared\Workflow\ApprovalRequests;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * TSH-2 · TSH-3 · TSH-4 · Hojas de tiempo (esquema Timesheet) y costeo por proyecto (esquema ProjectCost).
 *
 * Alcance (regla 6): el titular ve las suyas; el jefe, las de su equipo; RRHH, las de su alcance; el responsable de
 * un proyecto, las hojas con horas en su proyecto. Nadie decide su propia hoja. El costo por persona y por hora solo
 * viaja con time.timesheets.cost.view y su lectura queda en el registro de accesos (regla 7).
 */
final class TimesheetController
{
    public function __construct(
        private readonly Timesheets $sheets,
        private readonly TimesheetStateMachine $machine,
        private readonly ProjectCosting $costing,
        private readonly ApprovalRequests $approvals,
        private readonly SensitiveFields $sensitive,
        private readonly DataScope $scope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'string', 'max:80'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.to' => ['sometimes', 'date_format:Y-m-d'],
            'filter.project_id' => ['sometimes', 'uuid'],
            'filter.to_decide' => ['sometimes', 'boolean'],
        ]);
        $filter = $input['filter'] ?? [];
        $statuses = isset($filter['status']) ? explode(',', (string) $filter['status']) : [];
        if (array_diff($statuses, ['open', 'submitted', 'approved', 'rejected', 'locked']) !== []) {
            throw new AyniException('invalid_filter', 400, (string) trans('timesheets.sheets.invalid_filter'));
        }
        $query = $this->scoped($request, 'time.timesheets.view')
            ->when($statuses !== [], fn ($q) => $q->whereIn('status', $statuses))
            ->when(isset($filter['employment_id']), fn ($q) => $q->where('employment_id', $filter['employment_id']))
            ->when(isset($filter['from']), fn ($q) => $q->where('period_end', '>=', $filter['from']))
            ->when(isset($filter['to']), fn ($q) => $q->where('period_start', '<=', $filter['to']))
            ->when(isset($filter['project_id']), fn ($q) => $q->whereIn('id', DB::table('timesheet_entries')->where('project_id', $filter['project_id'])->select('timesheet_id')));
        if ((bool) ($filter['to_decide'] ?? false)) {
            // TSH-3 · Bandeja del aprobador: enviadas que puede decidir (no las propias).
            $own = $this->viewerEmployments($request);
            $query->where('status', 'submitted')->whereNotIn('employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own);
        }
        $rows = $query->orderByDesc('period_start')->limit(500)->get();

        return response()->json(['data' => $rows->map(fn (Timesheet $t): array => $this->view($t, $request))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'employment_id' => ['sometimes', 'nullable', 'uuid'],
            'period_start' => ['sometimes', 'date_format:Y-m-d'],
            'copy_previous' => ['sometimes', 'boolean'],
        ]);
        $employmentId = $this->employment($request, $input['employment_id'] ?? null);
        $sheet = $this->sheets->open($employmentId, (string) ($input['period_start'] ?? now('America/Lima')->toDateString()), (bool) ($input['copy_previous'] ?? false), $this->userId($request));

        return response()->json(['data' => $this->view($sheet, $request, true)], 201);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($this->find($request, $id, 'time.timesheets.view'), $request, true)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $sheet = $this->find($request, $id, 'time.timesheets.update');
        $this->assertOwnOrScoped($request, $sheet);
        $input = $request->validate([
            'entries' => ['sometimes', 'array', 'max:500'],
            'entries.*.project_id' => ['required', 'uuid'],
            'entries.*.project_task_id' => ['sometimes', 'nullable', 'uuid'],
            'entries.*.work_date' => ['required', 'date_format:Y-m-d'],
            'entries.*.hours' => ['required', 'numeric'],
            'entries.*.notes' => ['sometimes', 'nullable', 'string', 'max:500'],
            'justification' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status' => ['prohibited'],
        ]);
        $entries = [];
        if (isset($input['entries']) && is_array($input['entries'])) {
            foreach ($input['entries'] as $e) {
                $entries[] = ['project_id' => (string) $e['project_id'], 'project_task_id' => isset($e['project_task_id']) ? (string) $e['project_task_id'] : null,
                    'work_date' => (string) $e['work_date'], 'hours' => (string) $e['hours'], 'notes' => isset($e['notes']) ? (string) $e['notes'] : null];
            }
        } else {
            // Solo cambia la justificación: se conservan las horas.
            foreach (DB::table('timesheet_entries')->where('timesheet_id', $sheet->id)->get() as $e) {
                $entries[] = ['project_id' => (string) $e->project_id, 'project_task_id' => $e->project_task_id === null ? null : (string) $e->project_task_id,
                    'work_date' => substr((string) $e->work_date, 0, 10), 'hours' => (string) $e->hours, 'notes' => $e->notes === null ? null : (string) $e->notes];
            }
        }
        $sheet = $this->sheets->update($sheet, $entries, array_key_exists('justification', $input) ? (string) ($input['justification'] ?? '') : null);

        return response()->json(['data' => $this->view($sheet, $request, true)]);
    }

    public function submit(Request $request, string $id): JsonResponse
    {
        $sheet = $this->find($request, $id, 'time.timesheets.submit');
        $this->assertOwnOrScoped($request, $sheet);
        $input = $request->validate(['justification' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        return response()->json(['data' => $this->view($this->sheets->submit($sheet, $input['justification'] ?? null, $this->userId($request)), $request, true)]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $sheet = $this->findToDecide($request, $id, 'time.timesheets.approve');

        return response()->json(['data' => $this->view($this->sheets->approve($sheet, $this->userId($request)), $request, true)]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $sheet = $this->findToDecide($request, $id, 'time.timesheets.reject');
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return response()->json(['data' => $this->view($this->sheets->reject($sheet, $this->userId($request), (string) $input['reason']), $request, true)]);
    }

    /** TSH-4 · Costeo del tiempo aprobado por proyecto, cliente, centro de costo o persona. */
    public function costs(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'group_by' => ['sometimes', 'in:'.implode(',', ProjectCosting::GROUPS)],
            'project_id' => ['sometimes', 'uuid'],
        ]);
        $user = $request->user();
        abort_if($user === null, 401);
        $scope = $this->scope->employmentScope((string) $user->getAuthIdentifier(), 'time.timesheets.view');
        $own = $this->viewerEmployments($request);
        $rows = $this->costing->report((string) $input['from'], (string) $input['to'], (string) ($input['group_by'] ?? 'project'), $input['project_id'] ?? null,
            function ($q) use ($scope, $own): void {
                if ($scope === null) {
                    return;
                }
                [$sql, $bindings] = $scope;
                // El jefe ve el tiempo de su alcance; el responsable de un proyecto, todo el tiempo de su proyecto.
                $q->where(fn ($w) => $w->whereRaw("t.employment_id IN ({$sql})", $bindings)->orWhereIn('p.manager_employment_id', $own));
            });
        $permissions = $request->attributes->get('effective_permissions');
        $permissions = $permissions instanceof EffectivePermissions ? $permissions : new EffectivePermissions([], [], []);
        $persons = array_map(fn (array $r): ?string => isset($r['employment_id']) ? $this->personOf((string) $r['employment_id']) : null, $rows);
        $rows = $this->sensitive->presentMany('ProjectCost', $rows, $permissions, 'api', $persons);

        return response()->json(['data' => array_values($rows), 'meta' => ['total' => count($rows), 'from' => $input['from'], 'to' => $input['to'], 'group_by' => $input['group_by'] ?? 'project']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function view(Timesheet $t, Request $request, bool $detail = false): array
    {
        $status = (string) $t->status;
        $actions = $this->machine->allowedActions($status);
        $actions = array_values(array_diff($actions, [TimesheetStateMachine::LOCK]));
        if ($t->workflow_instance_id !== null && $status === 'submitted') {
            $actions = [];
        }
        $row = [
            'id' => (string) $t->id,
            'employment_id' => (string) $t->employment_id,
            'person_name' => $this->names([(string) $t->employment_id])[(string) $t->employment_id] ?? null,
            'period_start' => $t->day('period_start'),
            'period_end' => $t->day('period_end'),
            'status' => $status,
            'total_hours' => (string) $t->total_hours,
            'justification' => $t->justification,
            'submitted_at' => $t->submitted_at === null ? null : CarbonImmutable::parse($t->submitted_at)->toIso8601String(),
            'approved_at' => $t->approved_at === null ? null : CarbonImmutable::parse($t->approved_at)->toIso8601String(),
            'decided_by_user_id' => $t->decided_by_user_id,
            'decision_reason' => $t->decision_reason,
            'locked_at' => $t->locked_at === null ? null : CarbonImmutable::parse($t->locked_at)->toIso8601String(),
            'editable' => TimesheetStateMachine::editable($status),
            'approval_request_id' => $t->workflow_instance_id,
            'approval' => $t->workflow_instance_id === null ? null : $this->approvals->summary((string) $t->workflow_instance_id),
            'allowed_actions' => $actions,
            'entries' => [],
        ];
        if ($detail) {
            $row['entries'] = DB::table('timesheet_entries as e')->join('projects as p', 'p.id', '=', 'e.project_id')->leftJoin('project_tasks as k', 'k.id', '=', 'e.project_task_id')
                ->where('e.timesheet_id', $t->id)->orderBy('p.code')->orderBy('e.work_date')
                ->get(['e.id', 'e.project_id', 'p.code as project_code', 'p.name as project_name', 'e.project_task_id', 'k.name as task_name', 'e.work_date', 'e.hours', 'e.notes'])
                ->map(fn ($e): array => ['id' => (string) $e->id, 'project_id' => (string) $e->project_id, 'project_code' => (string) $e->project_code, 'project_name' => (string) $e->project_name,
                    'project_task_id' => $e->project_task_id, 'task_name' => $e->task_name, 'work_date' => substr((string) $e->work_date, 0, 10), 'hours' => (string) $e->hours, 'notes' => $e->notes])
                ->values()->all();
            $row['comparison'] = $this->sheets->comparison($t);
            $row['requires_justification'] = $row['comparison']['requires_justification'];
        }

        return $row;
    }

    /**
     * @return Builder<Timesheet>
     */
    private function scoped(Request $request, string $permission): Builder
    {
        $query = Timesheet::query();
        $user = $request->user();
        if ($user === null) {
            throw new AyniException('unauthenticated', 401);
        }
        $scope = $this->scope->employmentScope((string) $user->getAuthIdentifier(), $permission);
        if ($scope !== null) {
            [$sql, $bindings] = $scope;
            $own = $this->viewerEmployments($request);
            $query->where(function ($w) use ($sql, $bindings, $own): void {
                $w->whereRaw("timesheets.employment_id IN ({$sql})", $bindings)
                    ->orWhereIn('timesheets.employment_id', $own)
                    // TSH-3 · El responsable ve las hojas con horas en su proyecto.
                    ->orWhereIn('timesheets.id', DB::table('timesheet_entries as e')->join('projects as p', 'p.id', '=', 'e.project_id')
                        ->whereIn('p.manager_employment_id', $own === [] ? ['00000000-0000-0000-0000-000000000000'] : $own)->select('e.timesheet_id'));
            });
        }

        return $query;
    }

    private function find(Request $request, string $id, string $permission): Timesheet
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $sheet = $this->scoped($request, $permission)->whereKey($id)->first();
        abort_unless($sheet instanceof Timesheet, 404);

        return $sheet;
    }

    /** Puede decidir: en su alcance de aprobación o responsable de un proyecto de la hoja; nunca la propia. */
    private function findToDecide(Request $request, string $id, string $permission): Timesheet
    {
        $sheet = $this->find($request, $id, 'time.timesheets.view');
        $own = $this->viewerEmployments($request);
        if (in_array((string) $sheet->employment_id, $own, true)) {
            throw new AyniException('forbidden', 403, (string) trans('timesheets.sheets.not_own'));
        }
        $inScope = $this->scopedEmployment($request, (string) $sheet->employment_id, $permission);
        if (! $inScope && ! $this->sheets->managesProjectOf($sheet, $own)) {
            throw new AyniException('forbidden', 403, (string) trans('timesheets.sheets.not_approver'));
        }

        return $sheet;
    }

    /** El titular edita y envía la suya; quien tiene alcance sobre la persona, la de su equipo. */
    private function assertOwnOrScoped(Request $request, Timesheet $sheet): void
    {
        if (in_array((string) $sheet->employment_id, $this->viewerEmployments($request), true)) {
            return;
        }
        abort_unless($this->scopedEmployment($request, (string) $sheet->employment_id, 'time.timesheets.update'), 404);
    }

    private function scopedEmployment(Request $request, string $employmentId, string $permission): bool
    {
        $q = DB::table('employments')->where('id', $employmentId);
        $this->scope->applyEmployment($q, $request, $permission, 'employments.id');

        return $q->exists();
    }

    private function employment(Request $request, ?string $employmentId): string
    {
        $own = $this->viewerEmployments($request);
        if ($employmentId === null) {
            abort_if($own === [], 404);

            return $own[0];
        }
        if (in_array($employmentId, $own, true)) {
            return $employmentId;
        }
        abort_unless($this->scopedEmployment($request, $employmentId, 'time.timesheets.create'), 404);

        return $employmentId;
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

        return array_values(DB::table('employments')->where('person_id', $person)->whereNull('deleted_at')->whereNotIn('status', ['cancelled'])
            ->orderByDesc('hire_date')->pluck('id')->map(fn ($id): string => (string) $id)->all());
    }

    private function personOf(string $employmentId): ?string
    {
        $p = DB::table('employments')->where('id', $employmentId)->value('person_id');

        return $p === null ? null : (string) $p;
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        return DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->whereIn('e.id', $ids)
            ->get(['e.id', 'p.first_names', 'p.paternal_surname'])
            ->mapWithKeys(fn ($r): array => [(string) $r->id => trim($r->first_names.' '.$r->paternal_surname)])->all();
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
