<?php

namespace App\Modules\Payroll\Infrastructure\Subscribers;

use App\Modules\Payroll\Application\Accounting\JournalEntries;
use App\Modules\Payroll\Application\Accounting\ProvisionRuns;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * PRV-1 · PRV-2 · Al cerrar el periodo se genera su asiento contable (flujo «Asiento del periodo», paso 1) y,
 * si es la planilla regular del mes, la provisión mensual de la empresa con su asiento. Al reabrirlo, el asiento
 * no exportado se anula y el exportado queda marcado para reenvío (RN-PRV-07). Repetir el evento no duplica.
 */
final class AccountForClosedPeriod implements DomainEventSubscriber
{
    public function __construct(
        private readonly JournalEntries $entries,
        private readonly ProvisionRuns $provisions,
    ) {}

    public function consumerName(): string
    {
        return 'payroll.accounting_on_close';
    }

    public function handles(): array
    {
        return [DomainEventTypes::PAYROLL_CLOSED, DomainEventTypes::PAYROLL_REOPENED];
    }

    public function handle(OutboxEvent $event): void
    {
        $period = (string) ($event->payload['period_id'] ?? '');
        if ($period === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($event, $period): void {
            if ($event->event_type === DomainEventTypes::PAYROLL_REOPENED) {
                $this->entries->onPeriodReopened($period);

                return;
            }
            $this->entries->fromPayrollPeriod($period, null);
            $p = DB::table('payroll_periods AS p')->join('payroll_groups AS g', 'g.id', '=', 'p.payroll_group_id')->where('p.id', $period)
                ->first(['p.kind', 'p.period_year', 'p.period_number', 'g.legal_entity_id']);
            if ($p !== null && (string) $p->kind === 'regular') {
                $code = sprintf('%04d-%02d', (int) $p->period_year, (int) $p->period_number);
                $posted = DB::table('provision_runs')->where('legal_entity_id', $p->legal_entity_id)->where('period_code', $code)->whereIn('status', ['approved', 'posted'])->exists();
                if (! $posted) {
                    $this->provisions->calculate((string) $p->legal_entity_id, $code, $period, null);
                }
            }
        });
    }
}
