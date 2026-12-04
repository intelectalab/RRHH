<?php

namespace App\Modules\Payroll\Infrastructure\Subscribers;

use App\Modules\Payroll\Application\Accounting\AccountingExports;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/**
 * PRV-3 · RN-PRV-08 · Envío del asiento al ERP por el puerto, fuera de la transacción del cambio (outbox). La
 * clave de idempotencia es la exportación: un reintento no registra el asiento dos veces.
 */
final class SendAccountingExport implements DomainEventSubscriber
{
    public function __construct(private readonly AccountingExports $exports) {}

    public function consumerName(): string
    {
        return 'payroll.accounting_export_delivery';
    }

    public function handles(): array
    {
        return [DomainEventTypes::ACCOUNTING_ENTRY_EXPORTED];
    }

    public function handle(OutboxEvent $event): void
    {
        if (($event->payload['channel'] ?? '') !== 'api') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, fn () => $this->exports->deliver((string) $event->payload['export_id']));
    }
}
