<?php

namespace App\Modules\Attendance\Infrastructure\Subscribers;

use App\Modules\Attendance\Application\TimeBank;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;

/**
 * BHO-4 · Una ausencia compensatoria aprobada descuenta su descanso de la bolsa de horas; cancelada, lo devuelve.
 * Ambos pasos son idempotentes (uno por ausencia), así una entrega doble del evento no cambia el saldo.
 */
final class TimeBankCompensatoryAbsences implements DomainEventSubscriber
{
    public function __construct(private readonly TimeBank $bank, private readonly ModuleGate $modules) {}

    public function consumerName(): string
    {
        return 'attendance.time_bank_absences';
    }

    public function handles(): array
    {
        return [DomainEventTypes::ABSENCE_APPROVED, DomainEventTypes::ABSENCE_CANCELLED];
    }

    public function handle(OutboxEvent $event): void
    {
        $p = $event->payload;
        if (($p['category'] ?? null) !== 'compensatory') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($event, $p): void {
            if (! $this->modules->isEnabled('attendance')) {
                return;
            }
            $absence = (string) ($p['absence_request_id'] ?? '');
            if ($event->event_type === DomainEventTypes::ABSENCE_CANCELLED) {
                $this->bank->restoreAbsence($absence);

                return;
            }
            $hours = $p['hours'] ?? null;
            $this->bank->debitAbsence($absence, (string) $p['employment_id'], (string) $p['starts_on'], (string) $p['ends_on'],
                $hours === null ? null : (string) $hours);
        });
    }
}
