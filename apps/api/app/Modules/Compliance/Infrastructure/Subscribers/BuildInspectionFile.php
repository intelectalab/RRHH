<?php

namespace App\Modules\Compliance\Infrastructure\Subscribers;

use App\Modules\Compliance\Application\InspectionFiles;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/**
 * CUM-6 · Arma en segundo plano el expediente pedido. El servicio solo toma expedientes en construcción, así que una
 * entrega doble no lo arma dos veces.
 */
final class BuildInspectionFile implements DomainEventSubscriber
{
    public function __construct(private readonly InspectionFiles $files) {}

    public function consumerName(): string
    {
        return 'compliance.build_inspection_file';
    }

    public function handles(): array
    {
        return [DomainEventTypes::INSPECTION_FILE_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        $id = (string) ($event->payload['inspection_file_id'] ?? '');
        if ($id !== '') {
            TenancyScope::runAs($event->tenant_id, fn () => $this->files->build($id));
        }
    }
}
