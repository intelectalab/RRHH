<?php

namespace App\Modules\Reports\Infrastructure\Subscribers;

use App\Modules\Reports\Application\ReportService;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/**
 * RPT-2 · RN-RPT-07 · Ejecuta en segundo plano un reporte que superó el límite de filas. El servicio solo toma
 * ejecuciones en cola, así una entrega doble del evento no la repite.
 */
final class RunQueuedReport implements DomainEventSubscriber
{
    public function __construct(private readonly ReportService $reports) {}

    public function consumerName(): string
    {
        return 'reports.run_queued_report';
    }

    public function handles(): array
    {
        return [DomainEventTypes::REPORT_RUN_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        $id = (string) ($event->payload['run_id'] ?? '');
        if ($id !== '') {
            TenancyScope::runAs($event->tenant_id, fn () => $this->reports->processRun($id));
        }
    }
}
