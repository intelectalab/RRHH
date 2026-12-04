<?php

namespace App\Modules\Scheduling\Infrastructure\Workflow;

use App\Modules\Scheduling\Application\ShiftSwaps;
use App\Shared\Workflow\ApprovalOutcomeHandler;

/**
 * TUR-6 · WFL-4 · El motor de aprobaciones aplica aquí la decisión final sobre un intercambio de turnos, en la
 * misma transacción: aprobado intercambia ambos turnos; rechazado o anulado cierra la solicitud.
 */
final class ShiftSwapOutcome implements ApprovalOutcomeHandler
{
    public function __construct(private readonly ShiftSwaps $swaps) {}

    public function subjectType(): string
    {
        return ShiftSwaps::SUBJECT_TYPE;
    }

    public function approved(string $subjectId, string $approvalRequestId): void
    {
        $user = request()->user('ayni');
        $this->swaps->approvedByFlow($subjectId, $user === null ? null : (string) $user->getAuthIdentifier());
    }

    public function rejected(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->swaps->rejectedByFlow($subjectId, $reason);
    }

    public function cancelled(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->swaps->cancelledByFlow($subjectId, $reason);
    }
}
