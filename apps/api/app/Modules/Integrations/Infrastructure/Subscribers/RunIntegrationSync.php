<?php

namespace App\Modules\Integrations\Infrastructure\Subscribers;

use App\Modules\Integrations\Application\Synchronizer;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/** INT-1 · Corre la sincronización pedida fuera de la solicitud (una vez por evento: el resultado queda en la ejecución). */
final class RunIntegrationSync implements DomainEventSubscriber
{
    public function __construct(private readonly Synchronizer $synchronizer) {}

    public function consumerName(): string
    {
        return 'integrations.run_sync';
    }

    public function handles(): array
    {
        return [DomainEventTypes::INTEGRATION_SYNC_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, fn () => $this->synchronizer->execute((string) ($event->payload['run_id'] ?? '')));
    }
}
