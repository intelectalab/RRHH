<?php

namespace App\Modules\Scheduling\Application;

use App\Modules\Scheduling\Domain\ShiftAssignmentStateMachine;
use App\Modules\Scheduling\Domain\ShiftSwapStateMachine;
use App\Modules\Scheduling\Infrastructure\Models\ShiftAssignment;
use App\Modules\Scheduling\Infrastructure\Models\ShiftSwapRequest;
use App\Shared\Audit\AuditLogger;
use App\Shared\Exceptions\AyniException;
use App\Shared\Notifications\Notifier;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\OutboxService;
use App\Shared\Time\LocalDate;
use App\Shared\Workflow\ApprovalRequests;
use Illuminate\Support\Facades\DB;

/**
 * TUR-6 · Intercambio de turnos entre compañeros, el mismo día.
 *  1) Un trabajador propone cambiar su turno publicado por el de un compañero.
 *  2) El compañero acepta (o declina): al aceptar se valida el cambio (ausencias, jornada y descanso según la
 *     política) y entra al flujo de aprobación publicado para «shift_swap» (WFL-2), que decide el jefe.
 *  3) Aprobado: ambos turnos se intercambian en una sola transacción, quedan «changed» con historial y ambos
 *     reciben aviso (RN-TUR-05).
 */
final class ShiftSwaps
{
    public const SUBJECT_TYPE = 'shift_swap';

    public const NOTICE_REQUESTED = 'shifts.swap_requested';

    public const NOTICE_DECIDED = 'shifts.swap_decided';

    public function __construct(
        private readonly ShiftSwapStateMachine $machine,
        private readonly ShiftAssignmentStateMachine $assignments,
        private readonly ShiftPlanner $planner,
        private readonly SchedulingFacts $facts,
        private readonly ApprovalRequests $approvals,
        private readonly AuditLogger $audit,
        private readonly OutboxService $outbox,
        private readonly Notifier $notifier,
    ) {}

    public function propose(ShiftAssignment $mine, ShiftAssignment $theirs, ?string $reason, string $userId): ShiftSwapRequest
    {
        $this->assertSwappable($mine, $theirs);
        if (ShiftSwapRequest::query()->whereIn('status', ['pending', 'accepted'])
            ->where(fn ($q) => $q->whereIn('requester_assignment_id', [$mine->id, $theirs->id])->orWhereIn('counterpart_assignment_id', [$mine->id, $theirs->id]))->exists()) {
            throw new AyniException('conflict', 409, (string) trans('scheduling.swap_open'), [], ['reason' => 'swap_open']);
        }

        return DB::transaction(function () use ($mine, $theirs, $reason, $userId): ShiftSwapRequest {
            $swap = ShiftSwapRequest::query()->create([
                'requester_employment_id' => $mine->employment_id, 'counterpart_employment_id' => $theirs->employment_id,
                'requester_assignment_id' => $mine->id, 'counterpart_assignment_id' => $theirs->id,
                'requested_by_user_id' => $userId, 'reason' => $reason, 'status' => 'pending',
            ])->refresh();
            $this->audit->record('shift_swap.requested', self::SUBJECT_TYPE, $swap->id, null, $this->auditable($swap));
            $this->outbox->record(DomainEventTypes::SHIFT_SWAP_REQUESTED, self::SUBJECT_TYPE, $swap->id, [
                'shift_swap_request_id' => $swap->id, 'requester_employment_id' => $swap->requester_employment_id,
                'counterpart_employment_id' => $swap->counterpart_employment_id, 'date' => $mine->work_date,
            ]);
            $requester = $this->facts->employment($mine->employment_id, $mine->work_date);
            $this->notifier->notify(self::NOTICE_REQUESTED, $this->facts->usersOfEmployment($theirs->employment_id),
                ['employee' => $requester['person_name'] ?? '', 'date' => $mine->work_date], self::SUBJECT_TYPE, $swap->id);

            return $swap;
        });
    }

    /** El compañero acepta: se valida el intercambio y entra al flujo de aprobación. */
    public function accept(ShiftSwapRequest $swap, string $userId): ShiftSwapRequest
    {
        $this->machine->getNextState($swap->status, ShiftSwapStateMachine::ACCEPT);
        [$mine, $theirs] = $this->pair($swap);
        $this->assertSwappable($mine, $theirs);
        $this->validateExchange($mine, $theirs);

        return DB::transaction(function () use ($swap, $userId, $mine): ShiftSwapRequest {
            /** @var ShiftSwapRequest $locked */
            $locked = ShiftSwapRequest::query()->whereKey($swap->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditable($locked);
            $locked->status = $this->machine->getNextState($locked->status, ShiftSwapStateMachine::ACCEPT);
            $locked->accepted_at = now();
            $locked->save();
            $requester = $this->facts->employment($mine->employment_id, $mine->work_date);
            $approvalId = $this->approvals->start(self::SUBJECT_TYPE, $locked->id, (string) ($locked->requested_by_user_id ?? $userId), [
                'legal_entity_id' => $requester['legal_entity_id'] ?? null,
                'employment_id' => $locked->requester_employment_id,
                'date' => $mine->work_date,
                'accepted_by_user_id' => $userId,
            ]);
            // El motor pudo decidir en el acto (flujo sin aprobadores): no se pisa ese resultado.
            $locked->refresh();
            $locked->workflow_instance_id = $approvalId;
            $locked->save();
            $this->audit->record('shift_swap.accepted', self::SUBJECT_TYPE, $locked->id, $before, $this->auditable($locked));

            return $locked->refresh();
        });
    }

    /** El compañero no acepta. */
    public function decline(ShiftSwapRequest $swap, ?string $reason): ShiftSwapRequest
    {
        return $this->close($swap, ShiftSwapStateMachine::DECLINE, $reason, 'shift_swap.declined');
    }

    /** Quien lo pidió lo retira (también anula la aprobación en curso). */
    public function cancel(ShiftSwapRequest $swap, ?string $reason): ShiftSwapRequest
    {
        $this->machine->getNextState($swap->status, ShiftSwapStateMachine::CANCEL);

        return DB::transaction(function () use ($swap, $reason): ShiftSwapRequest {
            $result = $this->close($swap, ShiftSwapStateMachine::CANCEL, $reason, 'shift_swap.cancelled');
            if ($result->workflow_instance_id !== null) {
                $this->approvals->cancel($result->workflow_instance_id, $reason);
            }

            return $result;
        });
    }

    /** Decisión final del flujo: aprobado intercambia ambos turnos (RN-TUR-05). */
    public function approvedByFlow(string $swapId, ?string $deciderUserId): void
    {
        /** @var ShiftSwapRequest|null $swap */
        $swap = ShiftSwapRequest::query()->whereKey($swapId)->lockForUpdate()->first();
        if ($swap === null || ! $this->machine->can($swap->status, ShiftSwapStateMachine::APPROVE)) {
            return;
        }
        [$mine, $theirs] = $this->pair($swap, true);
        $this->assertSwappable($mine, $theirs);
        $before = $this->auditable($swap);
        foreach ([[$mine, $theirs], [$theirs, $mine]] as [$a, $b]) {
            $prior = ['shift_id' => $a->shift_id, 'is_rest_day' => $a->is_rest_day, 'status' => $a->status];
            $a->shift_id = $b->getOriginal('shift_id');
            $a->is_rest_day = (bool) $b->getOriginal('is_rest_day');
            $a->status = $this->assignments->getNextState($a->status, ShiftAssignmentStateMachine::CHANGE);
            $a->changed_at = now();
            $this->audit->record('shift_assignment.swapped', 'shift_assignment', $a->id, $prior,
                ['shift_id' => $a->shift_id, 'is_rest_day' => $a->is_rest_day, 'status' => $a->status, 'shift_swap_request_id' => $swap->id]);
        }
        $mine->save();
        $theirs->save();
        $swap->status = $this->machine->getNextState($swap->status, ShiftSwapStateMachine::APPROVE);
        $swap->decided_at = now();
        $swap->save();
        $this->audit->record('shift_swap.approved', self::SUBJECT_TYPE, $swap->id, $before, $this->auditable($swap) + ['decided_by_user_id' => $deciderUserId]);
        $this->outbox->record(DomainEventTypes::SHIFT_SWAP_APPROVED, self::SUBJECT_TYPE, $swap->id, [
            'shift_swap_request_id' => $swap->id, 'requester_employment_id' => $swap->requester_employment_id,
            'counterpart_employment_id' => $swap->counterpart_employment_id, 'date' => $mine->work_date,
        ]);
        $this->notifyDecision($swap, $mine->work_date, 'approved');
    }

    public function rejectedByFlow(string $swapId, ?string $reason): void
    {
        /** @var ShiftSwapRequest|null $swap */
        $swap = ShiftSwapRequest::query()->whereKey($swapId)->first();
        if ($swap === null || ! $this->machine->can($swap->status, ShiftSwapStateMachine::REJECT)) {
            return;
        }
        $date = (string) ShiftAssignment::query()->whereKey($swap->requester_assignment_id)->value('work_date');
        $this->close($swap, ShiftSwapStateMachine::REJECT, $reason, 'shift_swap.rejected');
        $this->notifyDecision($swap, $date, 'rejected');
    }

    public function cancelledByFlow(string $swapId, ?string $reason): void
    {
        /** @var ShiftSwapRequest|null $swap */
        $swap = ShiftSwapRequest::query()->whereKey($swapId)->first();
        if ($swap !== null && $this->machine->can($swap->status, ShiftSwapStateMachine::CANCEL)) {
            $this->close($swap, ShiftSwapStateMachine::CANCEL, $reason, 'shift_swap.cancelled');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ShiftSwapRequest $s): array
    {
        $mine = ShiftAssignment::query()->whereKey($s->requester_assignment_id)->first();
        $theirs = $s->counterpart_assignment_id === null ? null : ShiftAssignment::query()->whereKey($s->counterpart_assignment_id)->first();
        $date = $mine?->work_date;
        $requester = $date === null ? null : $this->facts->employment($s->requester_employment_id, $date);
        $counterpart = $date === null ? null : $this->facts->employment($s->counterpart_employment_id, $date);
        $approval = $s->workflow_instance_id === null ? null : $this->approvals->summary($s->workflow_instance_id);

        return [
            'id' => $s->id,
            'requester_employment_id' => $s->requester_employment_id,
            'requester_name' => $requester['person_name'] ?? null,
            'counterpart_employment_id' => $s->counterpart_employment_id,
            'counterpart_name' => $counterpart['person_name'] ?? null,
            'requester_assignment_id' => $s->requester_assignment_id,
            'counterpart_assignment_id' => $s->counterpart_assignment_id,
            'date' => $date,
            'requester_shift' => $mine === null ? null : $this->planner->present($mine),
            'counterpart_shift' => $theirs === null ? null : $this->planner->present($theirs),
            'status' => $s->status,
            'reason' => $s->reason,
            'accepted_at' => $s->accepted_at?->toIso8601String(),
            'decided_at' => $s->decided_at?->toIso8601String(),
            'decision_reason' => $s->decision_reason,
            'approval_request_id' => $s->workflow_instance_id,
            'approval' => $approval,
            'allowed_actions' => $this->machine->allowedActions($s->status),
            'created_at' => $s->created_at?->toIso8601String(),
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    private function close(ShiftSwapRequest $swap, string $action, ?string $reason, string $auditAction): ShiftSwapRequest
    {
        return DB::transaction(function () use ($swap, $action, $reason, $auditAction): ShiftSwapRequest {
            /** @var ShiftSwapRequest $locked */
            $locked = ShiftSwapRequest::query()->whereKey($swap->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditable($locked);
            $locked->status = $this->machine->getNextState($locked->status, $action);
            $locked->decided_at = now();
            $locked->decision_reason = $reason;
            $locked->save();
            $this->audit->record($auditAction, self::SUBJECT_TYPE, $locked->id, $before, $this->auditable($locked), $reason);

            return $locked;
        });
    }

    /**
     * @return array{0: ShiftAssignment, 1: ShiftAssignment}
     */
    private function pair(ShiftSwapRequest $swap, bool $lock = false): array
    {
        $q = fn (?string $id) => $lock ? ShiftAssignment::query()->whereKey($id)->lockForUpdate()->first() : ShiftAssignment::query()->whereKey($id)->first();
        $mine = $q($swap->requester_assignment_id);
        $theirs = $q($swap->counterpart_assignment_id);
        if (! $mine instanceof ShiftAssignment || ! $theirs instanceof ShiftAssignment) {
            throw new AyniException('conflict', 409, (string) trans('scheduling.swap_not_possible'), [], ['reason' => 'swap_not_possible']);
        }

        return [$mine, $theirs];
    }

    private function assertSwappable(ShiftAssignment $mine, ShiftAssignment $theirs): void
    {
        $problem = match (true) {
            $mine->employment_id === $theirs->employment_id => 'swap_same_person',
            $mine->work_date !== $theirs->work_date => 'swap_same_day',
            ! ShiftAssignmentStateMachine::inForce($mine->status) || ! ShiftAssignmentStateMachine::inForce($theirs->status) => 'swap_not_published',
            $mine->work_date < LocalDate::string() => 'swap_past',
            $mine->shift_id === $theirs->shift_id => 'swap_same_shift',
            default => null,
        };
        if ($problem !== null) {
            throw new AyniException('validation_failed', 422, (string) trans('scheduling.'.$problem), [['field' => 'counterpart_assignment_id', 'rule' => $problem, 'message' => (string) trans('scheduling.'.$problem)]]);
        }
    }

    /** Las mismas validaciones que el planificador, con los turnos ya intercambiados (M-TUR §6). */
    private function validateExchange(ShiftAssignment $mine, ShiftAssignment $theirs): void
    {
        $errors = [];
        foreach ([[$mine, $theirs->shift_id], [$theirs, $mine->shift_id]] as [$a, $shiftId]) {
            $check = $this->planner->check($a->employment_id, $a->work_date, $shiftId, $this->planner->series($a->employment_id, $a->work_date, $a->work_date));
            array_push($errors, ...$check['errors']);
        }
        if ($errors !== []) {
            throw ShiftPlanner::blocked($errors);
        }
    }

    private function notifyDecision(ShiftSwapRequest $swap, string $date, string $outcome): void
    {
        $users = array_values(array_unique(array_merge(
            $this->facts->usersOfEmployment($swap->requester_employment_id),
            $outcome === 'approved' ? $this->facts->usersOfEmployment($swap->counterpart_employment_id) : [],
        )));
        $this->notifier->notify(self::NOTICE_DECIDED, $users, ['date' => $date, 'outcome' => (string) trans('scheduling.swap_'.$outcome)], self::SUBJECT_TYPE, $swap->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function auditable(ShiftSwapRequest $s): array
    {
        return $s->only(['requester_employment_id', 'counterpart_employment_id', 'requester_assignment_id', 'counterpart_assignment_id', 'status', 'workflow_instance_id']);
    }
}
