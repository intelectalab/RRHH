<?php

namespace App\Modules\Attendance\Infrastructure\Workflow;

use App\Modules\Attendance\Application\OvertimeRequests;
use App\Modules\Attendance\Infrastructure\Models\OvertimeRequest;
use App\Shared\Workflow\ApprovalOutcomeHandler;

/**
 * BHO-1 · WFL-4 · El motor de aprobaciones aplica aquí la decisión sobre unas horas extra, en la misma
 * transacción, y se vuelve a calificar el sobretiempo del día (BHO-2).
 */
final class OvertimeRequestOutcome implements ApprovalOutcomeHandler
{
    public function __construct(private readonly OvertimeRequests $overtime) {}

    public function subjectType(): string
    {
        return OvertimeRequests::SUBJECT_TYPE;
    }

    public function approved(string $subjectId, string $approvalRequestId): void
    {
        $row = OvertimeRequest::query()->find($subjectId);
        if ($row instanceof OvertimeRequest) {
            $this->overtime->approve($row, self::user(), null, null, true);
        }
    }

    public function rejected(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $row = OvertimeRequest::query()->find($subjectId);
        if ($row instanceof OvertimeRequest) {
            $this->overtime->reject($row, self::user(), $reason, true);
        }
    }

    public function cancelled(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $row = OvertimeRequest::query()->find($subjectId);
        if ($row instanceof OvertimeRequest) {
            $this->overtime->cancel($row, self::user(), $reason, true);
        }
    }

    private static function user(): ?string
    {
        $user = request()->user('ayni');

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
