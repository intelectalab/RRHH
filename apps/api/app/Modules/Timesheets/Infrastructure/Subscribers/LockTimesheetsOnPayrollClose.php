<?php

namespace App\Modules\Timesheets\Infrastructure\Subscribers;

use App\Modules\Timesheets\Application\Timesheets;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * TSH-3 · ME-18 · RN-TSH-05 · Al cerrar un periodo de planilla, las hojas aprobadas de esa empresa hasta el fin del
 * periodo quedan bloqueadas: ya no se devuelven ni se editan. Idempotente: una hoja bloqueada no cambia.
 */
final class LockTimesheetsOnPayrollClose implements DomainEventSubscriber
{
    public function __construct(private readonly Timesheets $sheets, private readonly ModuleGate $modules) {}

    public function consumerName(): string
    {
        return 'timesheets.lock_on_payroll_close';
    }

    public function handles(): array
    {
        return [DomainEventTypes::PAYROLL_CLOSED];
    }

    public function handle(OutboxEvent $event): void
    {
        $periodId = (string) ($event->payload['period_id'] ?? '');
        if ($periodId === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($periodId): void {
            if (! $this->modules->isEnabled('timesheets')) {
                return;
            }
            $period = DB::table('payroll_periods as p')->join('payroll_groups as g', 'g.id', '=', 'p.payroll_group_id')
                ->where('p.id', $periodId)->first(['g.legal_entity_id', 'p.ends_on']);
            if ($period !== null) {
                $this->sheets->lockUntil((string) $period->legal_entity_id, substr((string) $period->ends_on, 0, 10));
            }
        });
    }
}
