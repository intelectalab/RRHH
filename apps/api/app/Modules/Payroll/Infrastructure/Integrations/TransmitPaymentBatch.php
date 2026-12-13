<?php

namespace App\Modules\Payroll\Infrastructure\Integrations;

use App\Modules\Payroll\Application\Payments\BankTransmissions;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/** INT-3 · Manda al banco el lote aprobado; si el banco falla, el outbox reintenta sin duplicar (clave del lote). */
final class TransmitPaymentBatch implements DomainEventSubscriber
{
    public function __construct(private readonly BankTransmissions $transmissions) {}

    public function consumerName(): string
    {
        return 'payroll.transmit_payment_batch';
    }

    public function handles(): array
    {
        return [DomainEventTypes::PAYMENT_BATCH_TRANSMISSION_APPROVED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, fn () => $this->transmissions->transmit((string) ($event->payload['payroll_payment_batch_id'] ?? '')));
    }
}
