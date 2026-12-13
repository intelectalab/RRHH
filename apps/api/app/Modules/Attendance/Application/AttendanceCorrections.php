<?php

namespace App\Modules\Attendance\Application;

use App\Modules\Attendance\Domain\CorrectionRequestStateMachine;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCorrectionRequest;
use App\Modules\Attendance\Infrastructure\Models\AttendancePunch;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Exceptions\BusinessRuleViolatedException;
use App\Shared\StateMachine\StatusLock;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Workflow\ApprovalRequests;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * ASI-9 · ME-14 · Regularización de marcas.
 *
 * El colaborador (o RRHH o su jefe por él) pide corregir una marca con la hora o el tipo correctos, motivo y
 * sustento opcional. Si la organización publicó un flujo «attendance_correction» (WFL-2), la aprobación la lleva el
 * motor; si no, la decide el jefe del equipo o RRHH desde la bandeja. Aprobada, se inserta la marca correctiva
 * enlazada a la original (o una marca nueva si faltaba) y se recalcula el día; la original no cambia (RN-ASI-01).
 * Con la asistencia del periodo cerrada no se admiten regularizaciones (RN-ASI-13).
 */
final class AttendanceCorrections
{
    public const SUBJECT_TYPE = 'attendance_correction';

    public const KINDS = ['missing_punch', 'wrong_time', 'wrong_kind', 'annul'];

    public function __construct(
        private readonly CorrectionRequestStateMachine $machine,
        private readonly PunchRecorder $recorder,
        private readonly PunchLedger $ledger,
        private readonly AttendanceDays $days,
        private readonly AttendancePeriods $periods,
        private readonly ApprovalRequests $approvals,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
    ) {}

    /**
     * @param  array{employment_id: string, kind: string, target_punch_id?: string|null, proposed_punched_at?: string|null, proposed_kind?: string|null, reason: string, evidence_file_id?: string|null}  $input
     */
    public function request(array $input, string $userId): AttendanceCorrectionRequest
    {
        $target = null;
        if ($input['kind'] !== 'missing_punch') {
            $targetId = (string) ($input['target_punch_id'] ?? '');
            $target = preg_match('/^[0-9a-f-]{36}$/i', $targetId) === 1
                ? AttendancePunch::query()->whereKey($targetId)->where('employment_id', $input['employment_id'])->first() : null;
            if (! $target instanceof AttendancePunch) {
                throw new AyniException('validation_failed', 422, (string) trans('attendance.corrections.target_required'));
            }
            if ($this->ledger->replaced([(string) $target->id]) !== [] || $target->entry_type === 'annulment' || (bool) $target->is_duplicate) {
                throw new AyniException('invalid_transition', 409, (string) trans('attendance.punches.not_correctable'));
            }
        }
        $at = isset($input['proposed_punched_at']) ? CarbonImmutable::parse($input['proposed_punched_at']) : null;
        $kind = $input['proposed_kind'] ?? null;
        $missing = match ($input['kind']) {
            'missing_punch' => $at === null || $kind === null,
            'wrong_time' => $at === null,
            'wrong_kind' => $kind === null,
            default => false,
        };
        if ($missing) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.corrections.proposal_required'));
        }
        if ($at !== null && $at->isAfter(CarbonImmutable::now())) {
            throw new AyniException('validation_failed', 422, (string) trans('attendance.punches.future'));
        }
        $reference = $at ?? CarbonImmutable::parse($target?->punched_at);
        $date = $this->days->dateOfPunch($input['employment_id'], $reference);
        $this->periods->assertOpen($input['employment_id'], $date);
        if ($target !== null && AttendanceCorrectionRequest::query()->where('target_punch_id', $target->id)->where('status', 'pending')->exists()) {
            throw new AyniException('conflict', 409, (string) trans('attendance.corrections.already_pending'));
        }

        return DB::transaction(function () use ($input, $userId, $target, $at, $kind, $date): AttendanceCorrectionRequest {
            $row = AttendanceCorrectionRequest::query()->create([
                'employment_id' => $input['employment_id'],
                'work_date' => $date,
                'requested_by_user_id' => $userId,
                'kind' => $input['kind'],
                'proposed_punched_at' => $at?->utc(),
                'proposed_kind' => $kind,
                'target_punch_id' => $target?->id,
                'reason' => $input['reason'],
                'evidence_file_id' => $input['evidence_file_id'] ?? null,
                'status' => 'pending',
            ]);
            $this->audit->record('attendance.correction.requested', self::SUBJECT_TYPE, (string) $row->id, null, $this->snapshot($row));
            $this->outbox->record(DomainEventTypes::ATTENDANCE_CORRECTION_REQUESTED, self::SUBJECT_TYPE, (string) $row->id, [
                'correction_request_id' => (string) $row->id, 'employment_id' => $input['employment_id'], 'date' => $date, 'kind' => $input['kind'],
            ]);
            // WFL-2 · Con un flujo publicado para este trámite, lo aprueba el motor; sin flujo, la bandeja del jefe.
            try {
                $approvalId = DB::transaction(fn (): string => $this->approvals->start(self::SUBJECT_TYPE, (string) $row->id, $userId, [
                    'employment_id' => $input['employment_id'], 'date' => $date, 'kind' => $input['kind'],
                ]));
                $row->refresh();
                $row->workflow_instance_id = $approvalId;
                $row->save();
            } catch (BusinessRuleViolatedException) {
                // Sin flujo activo (RN-WFL-01): queda pendiente para el jefe o RRHH.
            }

            return $row->refresh();
        });
    }

    public function approve(AttendanceCorrectionRequest $row, ?string $userId, ?string $reason = null, bool $byFlow = false): AttendanceCorrectionRequest
    {
        if (! $byFlow && $row->workflow_instance_id !== null) {
            throw new AyniException('managed_by_flow', 409, (string) trans('attendance.corrections.managed_by_flow'));
        }
        if ($byFlow && $row->status !== 'pending') {
            return $row;
        }
        $next = $this->machine->getNextState((string) $row->status, CorrectionRequestStateMachine::APPROVE);
        $date = substr((string) $row->work_date, 0, 10);
        $this->periods->assertOpen((string) $row->employment_id, $date);

        $result = DB::transaction(function () use ($row, $userId, $reason, $next, $date): AttendanceCorrectionRequest {
            StatusLock::hold($row, $this->machine);
            $before = $this->snapshot($row);
            $text = (string) $row->reason;
            if ($row->kind === 'missing_punch') {
                $punch = $this->recorder->insertManual((string) $row->employment_id, (string) $row->proposed_kind,
                    CarbonImmutable::parse($row->proposed_punched_at), $text, $userId, (string) $row->id);
            } else {
                $target = AttendancePunch::query()->whereKey($row->target_punch_id)->firstOrFail();
                $punch = $this->recorder->correct($target, [
                    'annul' => $row->kind === 'annul',
                    'kind' => $row->proposed_kind,
                    'punched_at' => $row->proposed_punched_at === null ? null : CarbonImmutable::parse($row->proposed_punched_at),
                    'reason' => $text,
                    'correction_request_id' => (string) $row->id,
                ], $userId);
            }
            $row->fill(['status' => $next, 'resolved_by_user_id' => $userId, 'resolved_at' => now(), 'decision_reason' => $reason, 'resulting_punch_id' => $punch->id])->save();
            $this->audit->record('attendance.correction.approved', self::SUBJECT_TYPE, (string) $row->id, $before, $this->snapshot($row), $reason);
            $this->outbox->record(DomainEventTypes::ATTENDANCE_CORRECTION_APPROVED, self::SUBJECT_TYPE, (string) $row->id, [
                'correction_request_id' => (string) $row->id, 'employment_id' => (string) $row->employment_id, 'date' => $date, 'punch_id' => (string) $punch->id,
            ]);

            return $row->refresh();
        });
        $this->days->calculate((string) $row->employment_id, $date);

        return $result;
    }

    public function reject(AttendanceCorrectionRequest $row, ?string $userId, ?string $reason, bool $byFlow = false): AttendanceCorrectionRequest
    {
        if (! $byFlow && $row->workflow_instance_id !== null) {
            throw new AyniException('managed_by_flow', 409, (string) trans('attendance.corrections.managed_by_flow'));
        }

        return $this->close($row, CorrectionRequestStateMachine::REJECT, $userId, $reason, $byFlow);
    }

    public function cancel(AttendanceCorrectionRequest $row, ?string $userId, ?string $reason, bool $byFlow = false): AttendanceCorrectionRequest
    {
        $result = $this->close($row, CorrectionRequestStateMachine::CANCEL, $userId, $reason, $byFlow);
        if (! $byFlow && $row->workflow_instance_id !== null) {
            $this->approvals->cancel((string) $row->workflow_instance_id, $reason);
        }

        return $result;
    }

    private function close(AttendanceCorrectionRequest $row, string $action, ?string $userId, ?string $reason, bool $byFlow): AttendanceCorrectionRequest
    {
        if ($byFlow && $row->status !== 'pending') {
            return $row;
        }
        $next = $this->machine->getNextState((string) $row->status, $action);

        return DB::transaction(function () use ($row, $next, $userId, $reason, $action): AttendanceCorrectionRequest {
            StatusLock::hold($row, $this->machine);
            $before = $this->snapshot($row);
            $row->fill(['status' => $next, 'resolved_by_user_id' => $userId, 'resolved_at' => now(), 'decision_reason' => $reason])->save();
            $this->audit->record('attendance.correction.'.($action === 'reject' ? 'rejected' : 'cancelled'), self::SUBJECT_TYPE, (string) $row->id, $before, $this->snapshot($row), $reason);

            return $row->refresh();
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(AttendanceCorrectionRequest $row): array
    {
        return [
            'employment_id' => $row->employment_id,
            'work_date' => substr((string) $row->work_date, 0, 10),
            'kind' => $row->kind,
            'target_punch_id' => $row->target_punch_id,
            'proposed_punched_at' => $row->proposed_punched_at === null ? null : CarbonImmutable::parse($row->proposed_punched_at)->toIso8601String(),
            'proposed_kind' => $row->proposed_kind,
            'status' => $row->status,
            'resulting_punch_id' => $row->resulting_punch_id,
        ];
    }
}
