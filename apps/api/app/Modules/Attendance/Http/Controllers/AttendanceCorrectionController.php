<?php

namespace App\Modules\Attendance\Http\Controllers;

use App\Modules\Attendance\Application\AttendanceCorrections;
use App\Modules\Attendance\Application\EmploymentClock;
use App\Modules\Attendance\Domain\CorrectionRequestStateMachine;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCorrectionRequest;
use App\Shared\Exceptions\AyniException;
use App\Shared\Permissions\DataScope;
use App\Shared\Workflow\ApprovalRequests;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * ASI-9 · ME-14 · Regularización de marcas (esquema AttendanceCorrection).
 *
 * El colaborador pide la suya; el jefe o RRHH, la de alguien de su alcance. Aprueba o rechaza el jefe del equipo
 * o RRHH (nunca la propia) o, si hay un flujo publicado, el centro de aprobaciones. Cancelar: quien la pidió.
 */
final class AttendanceCorrectionController
{
    public function __construct(
        private readonly AttendanceCorrections $corrections,
        private readonly CorrectionRequestStateMachine $machine,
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
            'filter.mine' => ['sometimes', 'in:true,false,1,0'],
        ]);
        $filter = $input['filter'] ?? [];
        $query = $this->scoped($request, 'time.attendance_days.view')
            ->when(isset($filter['status']), fn ($q) => $q->where('status', $filter['status']))
            ->when(isset($filter['employment_id']), fn ($q) => $q->where('employment_id', $filter['employment_id']))
            ->when(in_array($filter['mine'] ?? null, ['true', '1'], true), fn ($q) => $q->where('requested_by_user_id', $this->userId($request)));
        $rows = $query->orderByDesc('created_at')->limit(500)->get();

        return response()->json(['data' => $rows->map(fn (AttendanceCorrectionRequest $r): array => $this->view($r, $request))->values()->all(), 'meta' => ['total' => $rows->count()]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->view($this->find($request, $id, 'time.attendance_days.view'), $request)]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'employment_id' => ['sometimes', 'nullable', 'uuid'],
            'kind' => ['required', 'in:'.implode(',', AttendanceCorrections::KINDS)],
            'target_punch_id' => ['sometimes', 'nullable', 'uuid'],
            'proposed_punched_at' => ['sometimes', 'nullable', 'date'],
            'proposed_kind' => ['sometimes', 'nullable', 'in:in,out,break_start,break_end'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'evidence_file_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $employmentId = $input['employment_id'] ?? null;
        if ($employmentId === null) {
            $employmentId = $this->clock->own($this->viewerPerson($request));
        } else {
            $visible = DB::table('employments')->where('id', $employmentId);
            $this->scope->applyEmployment($visible, $request, 'time.attendance_corrections.create', 'employments.id');
            abort_unless($visible->exists(), 404);
        }
        if (isset($input['evidence_file_id']) && ! DB::table('stored_files')->where('id', $input['evidence_file_id'])->exists()) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.corrections.evidence_unknown'));
        }
        $row = $this->corrections->request([
            'employment_id' => $employmentId,
            'kind' => (string) $input['kind'],
            'target_punch_id' => $input['target_punch_id'] ?? null,
            'proposed_punched_at' => $input['proposed_punched_at'] ?? null,
            'proposed_kind' => $input['proposed_kind'] ?? null,
            'reason' => (string) $input['reason'],
            'evidence_file_id' => $input['evidence_file_id'] ?? null,
        ], (string) $this->userId($request));

        return response()->json(['data' => $this->view($row, $request)], 201);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        $row = $this->find($request, $id, 'time.attendance_corrections.approve');
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        $this->assertNotOwn($request, $row);

        return response()->json(['data' => $this->view($this->corrections->approve($row, $this->userId($request), $input['reason'] ?? null), $request)]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $row = $this->find($request, $id, 'time.attendance_corrections.approve');
        $input = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $this->assertNotOwn($request, $row);

        return response()->json(['data' => $this->view($this->corrections->reject($row, $this->userId($request), (string) $input['reason']), $request)]);
    }

    public function cancel(Request $request, string $id): JsonResponse
    {
        $row = $this->find($request, $id, 'time.attendance_corrections.create');
        $input = $request->validate(['reason' => ['sometimes', 'nullable', 'string', 'max:500']]);
        if ($row->requested_by_user_id !== $this->userId($request)) {
            throw new AyniException('forbidden', 403, (string) trans('attendance.corrections.only_requester'));
        }

        return response()->json(['data' => $this->view($this->corrections->cancel($row, $this->userId($request), $input['reason'] ?? null), $request)]);
    }

    /** Nadie decide la regularización de sus propias marcas. */
    private function assertNotOwn(Request $request, AttendanceCorrectionRequest $row): void
    {
        $person = $this->viewerPerson($request);
        if ($person !== null && DB::table('employments')->where('id', $row->employment_id)->where('person_id', $person)->exists()) {
            throw new AyniException('forbidden', 403, (string) trans('attendance.corrections.not_own'));
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function view(AttendanceCorrectionRequest $r, Request $request): array
    {
        $person = DB::table('employments as e')->join('people as p', 'p.id', '=', 'e.person_id')->where('e.id', $r->employment_id)
            ->first(['e.employee_code', 'p.first_names', 'p.paternal_surname']);
        $actions = $r->workflow_instance_id === null ? $this->machine->allowedActions((string) $r->status)
            : array_values(array_intersect($this->machine->allowedActions((string) $r->status), ['cancel']));
        if ($r->requested_by_user_id !== $this->userId($request)) {
            $actions = array_values(array_diff($actions, ['cancel']));
        }

        return [
            'id' => $r->id,
            'employment_id' => $r->employment_id,
            'person_name' => $person === null ? null : trim($person->first_names.' '.$person->paternal_surname),
            'employee_code' => $person?->employee_code,
            'date' => substr((string) $r->work_date, 0, 10),
            'kind' => $r->kind,
            'target_punch_id' => $r->target_punch_id,
            'proposed_punched_at' => $r->proposed_punched_at === null ? null : CarbonImmutable::parse($r->proposed_punched_at)->toIso8601String(),
            'proposed_kind' => $r->proposed_kind,
            'reason' => $r->reason,
            'evidence_file_id' => $r->evidence_file_id,
            'status' => $r->status,
            'requested_by_user_id' => $r->requested_by_user_id,
            'resolved_at' => $r->resolved_at === null ? null : CarbonImmutable::parse($r->resolved_at)->toIso8601String(),
            'decision_reason' => $r->decision_reason,
            'resulting_punch_id' => $r->resulting_punch_id,
            'approval_request_id' => $r->workflow_instance_id,
            'approval' => $r->workflow_instance_id === null ? null : $this->approvals->summary((string) $r->workflow_instance_id),
            'allowed_actions' => $actions,
            'created_at' => CarbonImmutable::parse($r->created_at)->toIso8601String(),
        ];
    }

    /**
     * @return Builder<AttendanceCorrectionRequest>
     */
    private function scoped(Request $request, string $permission): Builder
    {
        $query = AttendanceCorrectionRequest::query();
        $this->scope->applyEmployment($query, $request, $permission, 'attendance_correction_requests.employment_id');

        return $query;
    }

    private function find(Request $request, string $id, string $permission): AttendanceCorrectionRequest
    {
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $id) === 1, 404);
        $found = $this->scoped($request, $permission)->whereKey($id)->first();
        abort_unless($found instanceof AttendanceCorrectionRequest, 404);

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
