<?php

namespace App\Modules\Timesheets\Infrastructure\Workflow;

use App\Modules\Timesheets\Application\Timesheets;
use App\Modules\Timesheets\Infrastructure\Models\Timesheet;
use App\Shared\Workflow\ApprovalOutcomeHandler;

/**
 * TSH-3 · WFL-4 · El centro de aprobaciones aprueba o devuelve la hoja de tiempo enviada con un flujo «timesheet»
 * publicado. Cancelar la aprobación (no la usa el titular: la hoja se devuelve) deja la hoja devuelta con su motivo.
 */
final class TimesheetOutcome implements ApprovalOutcomeHandler
{
    public function __construct(private readonly Timesheets $sheets) {}

    public function subjectType(): string
    {
        return Timesheets::SUBJECT_TYPE;
    }

    public function approved(string $subjectId, string $approvalRequestId): void
    {
        $row = Timesheet::query()->find($subjectId);
        if ($row instanceof Timesheet && $row->status === 'submitted') {
            $this->sheets->approve($row, self::user(), true);
        }
    }

    public function rejected(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $row = Timesheet::query()->find($subjectId);
        if ($row instanceof Timesheet && $row->status === 'submitted') {
            $this->sheets->reject($row, self::user(), $reason ?? (string) trans('timesheets.sheets.returned_by_flow'), true);
        }
    }

    public function cancelled(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->rejected($subjectId, $approvalRequestId, $reason);
    }

    private static function user(): ?string
    {
        $user = request()->user('ayni');

        return $user === null ? null : (string) $user->getAuthIdentifier();
    }
}
