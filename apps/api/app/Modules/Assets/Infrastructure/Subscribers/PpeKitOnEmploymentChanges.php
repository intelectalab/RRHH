<?php

namespace App\Modules\Assets\Infrastructure\Subscribers;

use App\Modules\Assets\Application\Ppe;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * RN-ACT-07 · Al ingresar a un puesto con kit de EPP (alta, promoción o traslado) se crea la tarea de entrega para
 * RRHH o SST. Idempotente: una sola tarea por relación laboral y puesto.
 */
final class PpeKitOnEmploymentChanges implements DomainEventSubscriber
{
    public function __construct(private readonly Ppe $ppe) {}

    public function consumerName(): string
    {
        return 'assets.ppe_kit_on_employment_changes';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_HIRED, DomainEventTypes::EMPLOYEE_PROMOTED, DomainEventTypes::EMPLOYEE_TRANSFERRED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            $employment = (string) ($event->payload['employment_id'] ?? $event->payload['employee_id'] ?? '');
            $date = (string) ($event->payload['effective_on'] ?? $event->payload['hire_date'] ?? '');
            if ($employment === '' || $date === '' || ! DB::table('employments')->where('id', $employment)->exists()) {
                return;
            }
            DB::transaction(fn () => $this->ppe->kitTaskFor($employment, substr($date, 0, 10)));
        });
    }
}
