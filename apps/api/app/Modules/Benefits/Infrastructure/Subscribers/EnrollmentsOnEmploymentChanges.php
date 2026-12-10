<?php

namespace App\Modules\Benefits\Infrastructure\Subscribers;

use App\Modules\Benefits\Application\Enrollments;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * BNF-2 · RN-BNF-04 · Las reglas se reevalúan solas al cambiar los datos del colaborador: con una promoción o un
 * traslado termina lo que deja de corresponderle (el día anterior al cambio); con el cese termina todo en la fecha
 * del cese. Idempotente: lo ya terminado no se vuelve a tocar.
 */
final class EnrollmentsOnEmploymentChanges implements DomainEventSubscriber
{
    public function __construct(private readonly Enrollments $enrollments) {}

    public function consumerName(): string
    {
        return 'benefits.enrollments_on_employment_changes';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_TERMINATED, DomainEventTypes::EMPLOYEE_PROMOTED, DomainEventTypes::EMPLOYEE_TRANSFERRED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            $employment = (string) ($event->payload['employment_id'] ?? $event->payload['employee_id'] ?? '');
            if ($employment === '') {
                return;
            }
            $terminated = $event->event_type === DomainEventTypes::EMPLOYEE_TERMINATED;
            $date = (string) ($terminated ? ($event->payload['termination_date'] ?? '') : ($event->payload['effective_on'] ?? ''));
            if ($date === '') {
                return;
            }
            DB::transaction(fn (): int => $this->enrollments->reevaluate($employment, substr($date, 0, 10), $terminated ? 'termination' : 'eligibility'));
        });
    }
}
