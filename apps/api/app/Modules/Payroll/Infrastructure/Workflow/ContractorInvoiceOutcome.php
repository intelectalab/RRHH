<?php

namespace App\Modules\Payroll\Infrastructure\Workflow;

use App\Modules\Payroll\Application\Contractors\ContractorInvoices;
use App\Shared\Workflow\ApprovalOutcomeHandler;
use Illuminate\Support\Facades\DB;

/**
 * LOC-2 · WFL-2 · Decisión del flujo publicado para los recibos por honorarios: aprobado, el recibo queda con la
 * conformidad de quien decidió; rechazado o cancelado, queda rechazado con el motivo. Idempotente.
 */
final class ContractorInvoiceOutcome implements ApprovalOutcomeHandler
{
    public function __construct(private readonly ContractorInvoices $invoices) {}

    public function subjectType(): string
    {
        return ContractorInvoices::SUBJECT_TYPE;
    }

    public function approved(string $subjectId, string $approvalRequestId): void
    {
        $decider = DB::table('workflow_decisions AS d')->join('workflow_tasks AS t', 't.id', '=', 'd.workflow_task_id')
            ->where('t.workflow_instance_id', $approvalRequestId)->orderByDesc('d.decided_at')->value('d.decided_by_user_id');
        $this->invoices->approvedByFlow($subjectId, $decider === null ? null : (string) $decider);
    }

    public function rejected(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->invoices->rejectedByFlow($subjectId, $reason);
    }

    public function cancelled(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->invoices->rejectedByFlow($subjectId, $reason);
    }
}
