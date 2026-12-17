<?php

namespace App\Modules\Recruiting\Infrastructure\Integrations;

use App\Modules\Recruiting\Application\ExternalAssessments;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/** INT-7 · Envía la evaluación pedida al proveedor; si falla, el outbox reintenta sin duplicar (clave de la verificación). */
final class SendExternalAssessment implements DomainEventSubscriber
{
    public function __construct(private readonly ExternalAssessments $assessments) {}

    public function consumerName(): string
    {
        return 'recruiting.send_external_assessment';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EXTERNAL_ASSESSMENT_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, fn () => $this->assessments->send((string) ($event->payload['background_check_id'] ?? '')));
    }
}
