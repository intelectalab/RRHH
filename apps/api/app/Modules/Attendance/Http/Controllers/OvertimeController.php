<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Application\OvertimeRequests;
use App\Modules\Attendance\Domain\OvertimeRequestStateMachine;
use App\Modules\Attendance\Infrastructure\Models\OvertimeRecord;
use App\Modules\Attendance\Infrastructure\Models\OvertimeRequest;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Workflow\ApprovalRequests;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * BHO-1 · BHO-2 · Horas extra: solicitudes (esquema OvertimeRequest) y sobretiempo calificado por día y tramo
 * (esquema OvertimeRecord). El jefe decide en su equipo; RRHH en la organización; nadie decide las propias.
 */
final class OvertimeController
{
    public function __construct(
        private readonly OvertimeRequests $requests,
        private readonly OvertimeRequestStateMachine $machine,
        private readonly EmploymentClock $clock,
        private readonly ApprovalRequests $approvals,
        private readonly DataScope $scope,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'in:pending,approved,rejected,cancelled'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.to' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $filter = $input['filter'] ?? [];
        $query = OvertimeRequest::query();
        $this->scope->applyEmployment($query, $request, 'time.overtime_requests.view', 'overtime_requests.employment_id');
        $rows = $query->when(isset($filter['status']), fn ($q) => $q->where('status', $filter['status']))
            ->when(isset($filter['employment_id']), fn ($q) => $q->where('employment_id', $filter['employment_id']))
            ->when(isset($filter['from']), fn ($q) => $q->where('work_date', '>=', $filter['from']))
            ->when(isset($filter['to']), fn ($q) => $q->where('work_date', '<=', $filter['to']))
            ->orderByDesc('work_date')->orderByDesc('created_at')->limit(500)->get();

        return response()->json(['data' => $rows->map(fn (OvertimeRequest $r): array => $this->view($r, $request))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($this->find($request, $id, 'time.overtime_requests.view'), $request)]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'employment_id' => ['sometimes', 'nullable', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'compensation' => ['sometimes', 'nullable', 'in:pay,time_bank'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $employmentId = $this->employment($request, $input['employment_id'] ?? null, 'time.overtime_requests.create');
        $row = $this->requests->request([
            'employment_id' => $employmentId, 'date' => (string) $input['date'], 'minutes' => (int) $input['minutes'],
            'compensation' => $input['compensation'] ?? null, 'reason' => (string) $input['reason'],
        ], (string) $this->userId($request));

        return response()->json(['data' => $this->view($row, $request)], 201);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $row = $this->find($request, $id, 'time.overtime_requests.approve');
        $input = $request->validate(['compensation' => ['sometimes', 'nullable', 'in:pay,time_bank'], 'reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $this->assertNotOwn($request, (string) $row->employment_id);

        return response()->json(['data' => $this->view($this->requests->approve($row, $this->userId($request), $input['compensation'] ?? null, $input['reason'] ?? null), $request)]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $row = $this->find($request, $id, 'time.overtime_requests.reject');
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->assertNotOwn($request, (string) $row->employment_id);

        return response()->json(['data' => $this->view($this->requests->reject($row, $this->userId($request), (string) $input['reason']), $request)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $row = $this->find($request, $id, 'time.overtime_requests.cancel');
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);

        return response()->json(['data' => $this->view($this->requests->cancel($row, $this->userId($request), $input['reason'] ?? null), $request)]);
    }

    /**
     * BHO-2 · Sobretiempo calificado por día y tramo, con su explicación. Por defecto, el pendiente de decisión.
     */
    public function records(Request $request): JsonResponse
    {
        $input = $request->validate([
            'filter' => ['sometimes', 'array'],
            'filter.status' => ['sometimes', 'in:pending,approved,rejected,paid,banked'],
            'filter.employment_id' => ['sometimes', 'uuid'],
            'filter.from' => ['sometimes', 'date_format:Y-m-d'],
            'filter.to' => ['sometimes', 'date_format:Y-m-d'],
        ]);
        $filter = $input['filter'] ?? [];
        $query = OvertimeRecord::query();
        $this->scope->applyEmployment($query, $request, 'time.overtime_requests.view', 'overtime_records.employment_id');
        $rows = $query->where('status', (string) ($filter['status'] ?? 'pending'))
            ->when(isset($filter['employment_id']), fn ($q) => $q->where('employment_id', $filter['employment_id']))
            ->when(isset($filter['from']), fn ($q) => $q->where('work_date', '>=', $filter['from']))
            ->when(isset($filter['to']), fn ($q) => $q->where('work_date', '<=', $filter['to']))
            ->orderByDesc('work_date')->orderBy('tier')->limit(1000)->get();
        $names = $this->names($rows->pluck('employment_id')->map(fn ($id): string => (string) $id)->unique()->values()->all());

        return response()->json(['data' => $rows->map(fn (OvertimeRecord $r): array => [
            'id' => $r->id,
            'employment_id' => $r->employment_id,
            'person_name' => $names[$r->employment_id] ?? null,
            'attendance_day_id' => $r->attendance_day_id,
            'overtime_request_id' => $r->overtime_request_id,
            'date' => substr((string) $r->work_date, 0, 10),
            'tier' => $r->tier,
            'minutes' => (int) $r->minutes,
            'compensation' => $r->compensation,
            'status' => $r->status,
            'explanation' => is_array($r->explanation) ? $r->explanation : null,
        ])->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    /** BHO-1 · Reconocer el sobretiempo detectado y no autorizado de un día (pago o compensación). */
    public function approveDetected(Request $request): JsonResponse
    {
        return $this->decideDetected($request, 'approve', 'time.overtime_requests.approve');
    }

    /** BHO-1 · Rechazar con motivo el sobretiempo detectado y no autorizado de un día. */
    public function rejectDetected(Request $request): JsonResponse
    {
        return $this->decideDetected($request, 'reject', 'time.overtime_requests.reject');
    }

    private function decideDetected(Request $request, string $decision, string $permission): JsonResponse
    {
        $input = $request->validate([
            'employment_id' => ['required', 'uuid'],
            'date' => ['required', 'date_format:Y-m-d'],
            'minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
            'compensation' => ['sometimes', 'nullable', 'in:pay,time_bank'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $employmentId = $this->employment($request, (string) $input['employment_id'], $permission);
        $this->assertNotOwn($request, $employmentId);
        $row = $this->requests->decideDetected($employmentId, (string) $input['date'], $decision, isset($input['minutes']) ? (int) $input['minutes'] : null,
            $input['compensation'] ?? null, (string) $input['reason'], (string) $this->userId($request));

        return response()->json(['data' => $this->view($row, $request)], 201);
    }

    private function employment(Request $request, ?string $employmentId, string $permission): string
    {
        if ($employmentId === null) {
            return $this->clock->own($this->viewerPerson($request));
        }
        $visible = DB::table('employments')->where('id', $employmentId);
        $this->scope->applyEmployment($visible, $request, $permission, 'employments.id');
        abort_unless($visible->exists(), 404);

        return $employmentId;
    }

    private function assertNotOwn(Request $request, string $employmentId): void
    {
        $person = $this->viewerPerson($request);
        if ($person !== null && DB::table('employments')->where('id', $employmentId)->where('person_id', $person)->exists()) {
            throw new AyniException('forbidden', 403, (string) trans('attendance.overtime.not_own'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function view(OvertimeRequest $r, Request $request): array
    {
        $date = substr((string) $r->work_date, 0, 10);
        $actions = $r->workflow_instance_id === null ? $this->machine->allowedActions((string) $r->status)
            : array_values(array_intersect($this->machine->allowedActions((string) $r->status), ['cancel']));
        $worked = DB::table('attendance_days')->where('employment_id', $r->employment_id)->where('work_date', $date)->value('overtime_minutes');

        return [
            'id' => $r->id,
            'employment_id' => $r->employment_id,
            'person_name' => $this->names([(string) $r->employment_id])[(string) $r->employment_id] ?? null,
            'date' => $date,
            'minutes' => (int) $r->planned_minutes,
            'compensation' => $r->compensation,
            'reason' => $r->reason,
            'status' => $r->status,
            'is_after_the_fact' => (bool) $r->is_after_the_fact,
            'detected_minutes' => $worked === null ? null : (int) $worked,
            'requested_by_user_id' => $r->requested_by_user_id,
            'decided_at' => $r->decided_at === null ? null : CarbonImmutable::parse($r->decided_at)->toIso8601String(),
            'decision_reason' => $r->decision_reason,
            'approval_request_id' => $r->workflow_instance_id,
            'approval' => $r->workflow_instance_id === null ? null : $this->approvals->summary((string) $r->workflow_instance_id),
            'allowed_actions' => $actions,
        ];
    }

    /**
     * @param  array<int, string>  $ids
     * @return array<string, string>
     */
    private function names(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->whereIn('e.id', $ids)
            ->get(['e.id', 'p.first_names', 'p.paternal_surname'])
            ->mapWithKeys(fn ($r): array => [(string) $r->id => trim($r->first_names.' '.$r->paternal_surname)])->all();
    }

    private function find(Request $request, string $id, string $permission): OvertimeRequest
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        /** @var Builder<OvertimeRequest> $query */
        $query = OvertimeRequest::query();
        $this->scope->applyEmployment($query, $request, $permission, 'overtime_requests.employment_id');
        $found = $query->whereKey($id)->first();
        abort_unless($found instanceof OvertimeRequest, 404);

        return $found;
    }

    private function viewerPerson(Request $request): ?string
    {
        $user = $request->user();
        $person = $user === null ? null : DB::table('users')->where('id', $user->getAuthIdentifier())->value('person_id');

        return $person === null ? null : (string) $person;
    }

    private function userId(Request $request): ?string
    {
        $user = $request->user();

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
