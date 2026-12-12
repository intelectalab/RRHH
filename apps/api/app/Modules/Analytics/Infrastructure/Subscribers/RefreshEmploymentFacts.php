<?php

namespace App\Modules\Analytics\Infrastructure\Subscribers;

use App\Modules\Analytics\Application\AnalyticsLoader;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;

/**
 * ANA-1 · Carga incremental: un alta, cese, reingreso, traslado, cambio con fecha pasada o de sueldo recarga los hechos
 * de esa relación laboral sobre las fotos existentes. Es idempotente: recargar dos veces deja los mismos hechos.
 */
final class RefreshEmploymentFacts implements DomainEventSubscriber
{
    public function __construct(private readonly AnalyticsLoader $loader, private readonly ModuleGate $modules) {}

    public function consumerName(): string
    {
        return 'analytics.refresh_employment_facts';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_HIRED, DomainEventTypes::EMPLOYEE_TERMINATED, DomainEventTypes::EMPLOYEE_REHIRED,
            DomainEventTypes::EMPLOYEE_TRANSFERRED, DomainEventTypes::EMPLOYMENT_RETROACTIVE_CHANGE, DomainEventTypes::EMPLOYEE_COMPENSATION_CHANGED];
    }

    public function handle(OutboxEvent $event): void
    {
        $id = $event->aggregate_type === 'employment' ? (string) $event->aggregate_id : (string) ($event->payload['employment_id'] ?? '');
        if (preg_match('/^[0-9a-f-]{36}$/i', $id) !== 1) {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($id): void {
            if ($this->modules->isEnabled('analytics')) {
                $this->loader->forEmployment($id);
            }
        });
    }
}
