<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\OvertimeRequestStateMachine;
use App\Modules\Attendance\Infrastructure\Models\OvertimeRequest;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\BusinessRuleViolatedException;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\StateMachine\StatusLock;
use App\Shared\Time\ScheduledWork;
use App\Shared\Workflow\ApprovalRequests;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * BHO-1 · Solicitud y autorización de horas extra (ME-17).
 *
 * Se piden antes de trabajarlas (autorización previa) o después (regularización), con fecha, minutos, motivo y
 * destino (pago o bolsa de horas, según la política: «choice» admite ambos). Con un flujo «overtime_request»
 * publicado, aprueba el motor (WFL-2); si no, el jefe o RRHH desde la bandeja. Aprobar indica si se paga o se
 * compensa. El sobretiempo detectado sin autorización queda «por calificar» y el jefe lo reconoce o lo rechaza
 * desde la misma bandeja: esa decisión es una solicitud posterior ya resuelta, con su motivo y su autor.
 * Cada decisión vuelve a calificar el día (BHO-2). Un trabajador no sujeto a control no registra horas extra
 * (RN-BHO-06).
 */
final class OvertimeRequests
{
    public const SUBJECT_TYPE = 'overtime_request';

    public function __construct(
        private readonly OvertimeRequestStateMachine $machine,
        private readonly ScheduledWork $schedule,
        private readonly EmploymentClock $clock,
        private readonly AttendanceDays $days,
        private readonly AttendancePeriods $periods,
        private readonly ApprovalRequests $approvals,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array{employment_id: string, date: string, minutes: int, compensation?: string|null, reason: string}  $input
     */
    public function request(array $input, string $userId): OvertimeRequest
    {
        $compensation = $this->compensation($input['employment_id'], $input['date'], $input['compensation'] ?? null);
        $this->assertSubject($input['employment_id'], $input['date']);
        if (OvertimeRequest::query()->where('employment_id', $input['employment_id'])->where('work_date', $input['date'])->where('status', 'pending')->exists()) {
            throw new AyniException('conflict', 409, (string) trans('attendance.overtime.already_pending'));
        }
        $today = $this->clock->dayBounds($input['employment_id'])[2];

        return DB::transaction(function () use ($input, $userId, $compensation, $today): OvertimeRequest {
            $row = OvertimeRequest::query()->create([
                'employment_id' => $input['employment_id'], 'work_date' => $input['date'], 'planned_minutes' => $input['minutes'],
                'reason' => $input['reason'], 'requested_by_user_id' => $userId, 'status' => 'pending', 'compensation' => $compensation,
                'is_after_the_fact' => $input['date'] < $today,
            ]);
            $this->audit->record('overtime.requested', self::SUBJECT_TYPE, (string) $row->id, null, $this->snapshot($row));
            $this->outbox->record(DomainEventTypes::OVERTIME_REQUESTED, self::SUBJECT_TYPE, (string) $row->id, [
                'overtime_request_id' => (string) $row->id, 'employment_id' => $input['employment_id'], 'date' => $input['date'], 'minutes' => $input['minutes'],
            ]);
            try {
                $approvalId = DB::transaction(fn (): string => $this->approvals->start(self::SUBJECT_TYPE, (string) $row->id, $userId, [
                    'employment_id' => $input['employment_id'], 'date' => $input['date'], 'minutes' => $input['minutes'], 'compensation' => $compensation,
                ]));
                $row->refresh();
                $row->workflow_instance_id = $approvalId;
                $row->save();
            } catch (BusinessRuleViolatedException) {
                // Sin flujo activo (RN-WFL-01): lo decide el jefe o RRHH desde la bandeja.
            }

            return $row->refresh();
        });
    }

    /**
     * El jefe reconoce (approve) o rechaza (reject) el sobretiempo detectado y no autorizado de un día: queda como
     * una solicitud posterior ya resuelta por el mismo jefe, con su motivo.
     */
    public function decideDetected(string $employmentId, string $date, string $decision, ?int $minutes, ?string $compensation, string $reason, string $userId): OvertimeRequest
    {
        $pending = (int) DB::table('overtime_records')->where('employment_id', $employmentId)->where('work_date', $date)->where('status', 'pending')->sum('minutes');
        if ($pending <= 0) {
            throw new AyniException('nothing_pending', 409, (string) trans('attendance.overtime.nothing_pending'));
        }
        $this->periods->assertOpen($employmentId, $date);
        $compensation = $this->compensation($employmentId, $date, $compensation);
        $minutes = $minutes === null ? $pending : min($minutes, $pending);

        $row = DB::transaction(function () use ($employmentId, $date, $decision, $minutes, $compensation, $reason, $userId): OvertimeRequest {
            $row = OvertimeRequest::query()->create([
                'employment_id' => $employmentId, 'work_date' => $date, 'planned_minutes' => $minutes, 'reason' => $reason,
                'requested_by_user_id' => $userId, 'status' => $decision === 'approve' ? 'approved' : 'rejected', 'compensation' => $compensation,
                'is_after_the_fact' => true, 'decided_by_user_id' => $userId, 'decided_at' => now(), 'decision_reason' => $reason,
            ]);
            $this->audit->record($decision === 'approve' ? 'overtime.recognized' : 'overtime.rejected', self::SUBJECT_TYPE, (string) $row->id, null, $this->snapshot($row), $reason);
            $this->decidedEvent($row);

            return $row->refresh();
        });
        $this->days->requalify($employmentId, $date);

        return $row;
    }

    public function approve(OvertimeRequest $row, ?string $userId, ?string $compensation, ?string $reason, bool $byFlow = false): OvertimeRequest
    {
        if (! $byFlow && $row->workflow_instance_id !== null) {
            throw new AyniException('managed_by_flow', 409, (string) trans('attendance.corrections.managed_by_flow'));
        }
        if ($byFlow && $row->status !== 'pending') {
            return $row;
        }
        $next = $this->machine->getNextState((string) $row->status, OvertimeRequestStateMachine::APPROVE);
        $date = substr((string) $row->work_date, 0, 10);
        $chosen = $compensation === null ? (string) $row->compensation : $this->compensation((string) $row->employment_id, $date, $compensation);

        return $this->decide($row, $next, $userId, $reason, ['compensation' => $chosen], 'overtime.approved');
    }

    public function reject(OvertimeRequest $row, ?string $userId, ?string $reason, bool $byFlow = false): OvertimeRequest
    {
        if (! $byFlow && $row->workflow_instance_id !== null) {
            throw new AyniException('managed_by_flow', 409, (string) trans('attendance.corrections.managed_by_flow'));
        }
        if ($byFlow && $row->status !== 'pending') {
            return $row;
        }
        $next = $this->machine->getNextState((string) $row->status, OvertimeRequestStateMachine::REJECT);

        return $this->decide($row, $next, $userId, $reason, [], 'overtime.rejected');
    }

    public function cancel(OvertimeRequest $row, ?string $userId, ?string $reason, bool $byFlow = false): OvertimeRequest
    {
        if ($byFlow && $row->status !== 'pending') {
            return $row;
        }
        $next = $this->machine->getNextState((string) $row->status, OvertimeRequestStateMachine::CANCEL);
        $date = substr((string) $row->work_date, 0, 10);
        // Una autorización ya usada (el día llegó) no se cancela: se rechaza el sobretiempo desde la bandeja.
        if ($row->status === 'approved' && $date <= $this->clock->dayBounds((string) $row->employment_id)[2]) {
            throw new AyniException('invalid_transition', 409, (string) trans('attendance.overtime.already_worked'));
        }
        $result = $this->decide($row, $next, $userId, $reason, [], 'overtime.cancelled');
        if (! $byFlow && $row->workflow_instance_id !== null) {
            $this->approvals->cancel((string) $row->workflow_instance_id, $reason);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function decide(OvertimeRequest $row, string $next, ?string $userId, ?string $reason, array $extra, string $action): OvertimeRequest
    {
        $date = substr((string) $row->work_date, 0, 10);
        $this->periods->assertOpen((string) $row->employment_id, $date);
        $result = DB::transaction(function () use ($row, $next, $userId, $reason, $extra, $action): OvertimeRequest {
            StatusLock::hold($row, $this->machine);
            $before = $this->snapshot($row);
            $row->fill($extra + ['status' => $next, 'decided_by_user_id' => $userId, 'decided_at' => now(), 'decision_reason' => $reason])->save();
            $this->audit->record($action, self::SUBJECT_TYPE, (string) $row->id, $before, $this->snapshot($row), $reason);
            if (in_array($next, ['approved', 'rejected'], true)) {
                $this->decidedEvent($row);
            }

            return $row->refresh();
        });
        $this->days->requalify((string) $row->employment_id, $date);

        return $result;
    }

    private function decidedEvent(OvertimeRequest $row): void
    {
        $this->outbox->record(DomainEventTypes::OVERTIME_DECIDED, self::SUBJECT_TYPE, (string) $row->id, [
            'overtime_request_id' => (string) $row->id, 'employment_id' => (string) $row->employment_id,
            'date' => substr((string) $row->work_date, 0, 10), 'status' => (string) $row->status, 'compensation' => (string) $row->compensation,
        ]);
    }

    /** Destino según la política: «pay» o «time_bank» fijos; «choice» acepta el pedido (por defecto, pago). */
    private function compensation(string $employmentId, string $date, ?string $wanted): string
    {
        $policy = $this->schedule->policy($employmentId, $date);
        $mode = (string) ($policy['overtime_compensation'] ?? 'pay');
        if ($mode === 'choice') {
            return $wanted === 'time_bank' ? 'time_bank' : 'pay';
        }
        if ($wanted !== null && $wanted !== $mode) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.overtime.compensation_not_allowed'));
        }

        return $mode;
    }

    private function assertSubject(string $employmentId, string $date): void
    {
        $day = $this->schedule->day($employmentId, $date);
        if ($day['attendance_exempt']) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.overtime.exempt'));
        }
        $this->periods->assertOpen($employmentId, $date);
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(OvertimeRequest $row): array
    {
        return [
            'employment_id' => $row->employment_id,
            'work_date' => substr((string) $row->work_date, 0, 10),
            'planned_minutes' => (int) $row->planned_minutes,
            'compensation' => $row->compensation,
            'status' => $row->status,
            'is_after_the_fact' => (bool) $row->is_after_the_fact,
            'decided_at' => $row->decided_at === null ? null : CarbonImmutable::parse($row->decided_at)->toIso8601String(),
        ];
    }
}
