<?php

namespace App\Modules\Recruiting\Infrastructure\Subscribers;

use App\Modules\Recruiting\Application\Candidates;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/**
 * PRI-1 · RN-PRI-02 · La revocación del consentimiento de un candidato detiene su tratamiento: sale de la base de
 * talento y su plazo de conservación vence hoy (idempotente: repetir el evento deja el mismo estado).
 */
final class CandidateConsentRevoked implements DomainEventSubscriber
{
    public function __construct(private readonly Candidates $candidates) {}

    public function consumerName(): string
    {
        return 'recruiting.candidate_consent_revoked';
    }

    public function handles(): array
    {
        return [DomainEventTypes::PRIVACY_CONSENT_REVOKED];
    }

    public function handle(OutboxEvent $event): void
    {
        $candidate = (string) ($event->payload['candidate_id'] ?? '');
        if ($candidate === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, fn () => $this->candidates->consentRevoked($candidate));
    }
}
