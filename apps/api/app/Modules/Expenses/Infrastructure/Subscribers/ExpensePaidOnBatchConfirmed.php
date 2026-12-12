<?php

namespace App\Modules\Expenses\Infrastructure\Subscribers;

use App\Modules\Expenses\Application\ExpensePayments;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * GAS-6 · Al confirmarse un lote de reembolso de gastos, los informes abonados pasan a pagado y los rechazados quedan
 * libres para otro lote. Idempotente: solo cambia los informes que siguen aprobados por finanzas.
 */
final class ExpensePaidOnBatchConfirmed implements DomainEventSubscriber
{
    public function __construct(private readonly ExpensePayments $payments) {}

    public function consumerName(): string
    {
        return 'expenses.paid_on_batch_confirmed';
    }

    public function handles(): array
    {
        return [DomainEventTypes::PAYMENT_BATCH_CONFIRMED];
    }

    public function handle(OutboxEvent $event): void
    {
        if (($event->payload['kind'] ?? null) !== 'expense') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            $paid = array_values(array_map('strval', (array) ($event->payload['paid_item_ids'] ?? [])));
            DB::transaction(fn (): int => $this->payments->onBatchConfirmed((string) $event->payload['batch_id'], $paid, (string) $event->payload['payment_date']));
        });
    }
}
