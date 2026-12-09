<?php

namespace App\Modules\Recruiting\Infrastructure\Workflow;

use App\Modules\Recruiting\Application\JobOffers;
use App\Shared\Workflow\ApprovalOutcomeHandler;

/**
 * ENT-5 · WFL-4 · Decisión del flujo de aprobación de la oferta: aprobada pasa a «Aprobada»; rechazada o cancelada
 * vuelve a borrador con el motivo (ME-07 · devolver).
 */
final class JobOfferOutcome implements ApprovalOutcomeHandler
{
    public function __construct(private readonly JobOffers $offers) {}

    public function subjectType(): string
    {
        return JobOffers::SUBJECT_TYPE;
    }

    public function approved(string $subjectId, string $approvalRequestId): void
    {
        $this->offers->fromFlow($subjectId, 'approved', null);
    }

    public function rejected(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->offers->fromFlow($subjectId, 'rejected', $reason);
    }

    public function cancelled(string $subjectId, string $approvalRequestId, ?string $reason): void
    {
        $this->offers->fromFlow($subjectId, 'cancelled', $reason);
    }
}
