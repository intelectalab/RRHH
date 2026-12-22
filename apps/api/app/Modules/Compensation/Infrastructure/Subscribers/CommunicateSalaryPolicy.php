<?php

namespace App\Modules\Compensation\Infrastructure\Subscribers;

use App\Modules\Compensation\Application\PayEquity;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Time\LocalDate;
use Illuminate\Support\Facades\DB;

/**
 * COM-7 · RN-COM-08 · Al ingreso, al cambio de puesto (promoción o traslado) y al cambio de remuneración se genera la
 * comunicación de la política salarial vigente de la razón social, para su acuse. Idempotente por evento de origen.
 */
final class CommunicateSalaryPolicy implements DomainEventSubscriber
{
    public function __construct(private readonly PayEquity $equity) {}

    public function consumerName(): string
    {
        return 'compensation.communicate_salary_policy';
    }

    public function handles(): array
    {
        return [
            DomainEventTypes::EMPLOYEE_HIRED,
            DomainEventTypes::EMPLOYEE_PROMOTED,
            DomainEventTypes::EMPLOYEE_TRANSFERRED,
            DomainEventTypes::EMPLOYEE_COMPENSATION_CHANGED,
        ];
    }

    public function handle(OutboxEvent $event): void
    {
        // employee.hired lleva la relación en employee_id; los demás, en employment_id.
        $employmentId = $event->payload['employment_id'] ?? $event->payload['employee_id'] ?? null;
        if (! is_string($employmentId)) {
            return;
        }
        $employment = DB::table('employments')->where('id', $employmentId)->first(['id', 'legal_entity_id']);
        if ($employment === null) {
            return;
        }
        $policy = $this->equity->currentPolicy((string) $employment->legal_entity_id, LocalDate::string());
        if ($policy === null) {
            return;
        }
        $trigger = match ($event->event_type) {
            DomainEventTypes::EMPLOYEE_HIRED => 'hire',
            DomainEventTypes::EMPLOYEE_COMPENSATION_CHANGED => 'salary_change',
            default => 'position_change',
        };
        $this->equity->communicate((string) $policy->id, $employmentId, $trigger, (string) $event->id);
    }
}
