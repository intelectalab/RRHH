<?php

namespace App\Modules\Recruiting\Infrastructure\Integrations;

use App\Modules\Recruiting\Application\ExternalAssessments;
use App\Shared\Integrations\Sync\SyncContext;
use App\Shared\Integrations\Sync\SyncHandler;

/** INT-7 · Sincronización de evaluaciones externas: trae los resultados a la ficha del candidato. */
final class AssessmentSyncHandler implements SyncHandler
{
    public function __construct(private readonly ExternalAssessments $assessments) {}

    public function categories(): array
    {
        return ['ats'];
    }

    public function resources(): array
    {
        return ['assessment_results'];
    }

    public function direction(string $resource): string
    {
        return 'inbound';
    }

    public function run(SyncContext $context, string $resource): array
    {
        return $this->assessments->receive($context);
    }
}
