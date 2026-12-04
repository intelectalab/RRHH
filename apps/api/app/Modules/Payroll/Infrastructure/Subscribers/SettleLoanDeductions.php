<?php

namespace App\Modules\Payroll\Infrastructure\Subscribers;

use App\Modules\Payroll\Application\Loans\LoanDeductions;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/**
 * PRE-3 · Al cerrar el periodo las cuotas programadas quedan descontadas, baja el saldo del préstamo (en pago o
 * pagado) y los adelantos pasan a descontados (ME-21, ME-22). Idempotente por estado.
 */
final class SettleLoanDeductions implements DomainEventSubscriber
{
    public function __construct(private readonly LoanDeductions $deductions) {}

    public function consumerName(): string
    {
        return 'payroll.loan_deductions_on_close';
    }

    public function handles(): array
    {
        return [DomainEventTypes::PAYROLL_CLOSED];
    }

    public function handle(OutboxEvent $event): void
    {
        $period = (string) ($event->payload['period_id'] ?? '');
        if ($period === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, fn () => $this->deductions->onPeriodClosed($period));
    }
}
