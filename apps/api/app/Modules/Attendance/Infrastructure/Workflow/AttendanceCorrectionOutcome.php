<?php

namespace App\Modules\Attendance\Infrastructure\Workflow;

use App\Modules\Attendance\Application\AttendanceCorrections;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCorrectionRequest;
use App\Shared\Workflow\ApprovalOutcomeHandler;

/**
 * ASI-9 · WFL-4 · El motor de aprobaciones aplica aquí la decisión sobre una regularización de marca, en la misma
 * transacción: aprobada, se inserta la marca correctiva enlazada a la original y se recalcula el día.
 */
final class AttendanceCorrectionOutcome implements ApprovalOutcomeHandler
{
    public function __construct(private readonly AttendanceCorrections $corrections) {}

    public function subjectType(): string
    {
        return AttendanceCorrections::SUBJECT_TYPE;
    }

    public function approved(string $subjectId, string $approvalRequestId): void
    {
        $row = AttendanceCorrectionRequest::query()->find($subjectId);
        if ($row instanceof AttendanceCorrectionRequest) {
            $this->corrections->approve($row, self::user(), null, true);
        }
    }

    public function rejected(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $row = AttendanceCorrectionRequest::query()->find($subjectId);
        if ($row instanceof AttendanceCorrectionRequest) {
            $this->corrections->reject($row, self::user(), $reason, true);
        }
    }

    public function cancelled(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $row = AttendanceCorrectionRequest::query()->find($subjectId);
        if ($row instanceof AttendanceCorrectionRequest) {
            $this->corrections->cancel($row, self::user(), $reason, true);
        }
    }

    private static function user(): ?string
    {
        $user = request()->user('ayni');

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
