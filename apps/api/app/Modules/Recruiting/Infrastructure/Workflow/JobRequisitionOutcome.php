<?php

namespace App\Modules\Recruiting\Infrastructure\Workflow;

use App\Modules\Recruiting\Application\JobRequisitions;
use App\Shared\Workflow\ApprovalOutcomeHandler;

/**
 * ATS-2 · WFL-4 · Decisión del flujo de aprobación de la vacante: aprobada pasa a «Aprobada»; rechazada o cancelada
 * vuelve a borrador con el motivo (ME-05 · devolver).
 */
final class JobRequisitionOutcome implements ApprovalOutcomeHandler
{
    public function __construct(private readonly JobRequisitions $requisitions) {}

    public function subjectType(): string
    {
        return JobRequisitions::SUBJECT_TYPE;
    }

    public function approved(string $subjectId, string $approvalRequestId): void
    {
        $this->requisitions->fromFlow($subjectId, 'approved', null);
    }

    public function rejected(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->requisitions->fromFlow($subjectId, 'rejected', $reason);
    }

    public function cancelled(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->requisitions->fromFlow($subjectId, 'cancelled', $reason);
    }
}
