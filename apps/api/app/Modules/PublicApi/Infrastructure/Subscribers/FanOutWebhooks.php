<?php

namespace App\Modules\PublicApi\Infrastructure\Subscribers;

use App\Modules\PublicApi\Application\WebhookDeliveries;
use App\Modules\PublicApi\Domain\PublicEvents;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * API-4 · Los eventos del catálogo público salen del outbox hacia las suscripciones de webhook de la organización
 * (solo con el módulo de API e integraciones contratado). Crea las entregas en la misma transacción del consumo del
 * evento y las intenta al confirmarla; las que fallen las retoma la tarea webhooks:deliver con espera creciente.
 */
final class FanOutWebhooks implements DomainEventSubscriber
{
    public function __construct(
        private readonly WebhookDeliveries $deliveries,
        private readonly ModuleGate $modules,
    ) {}

    public function consumerName(): string
    {
        return 'public_api.webhook_fan_out';
    }

    public function handles(): array
    {
        return PublicEvents::internalTypes();
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            $this->modules->forget();
            if (! $this->modules->isEnabled('integrations')) {
                return;
            }
            $tenant = $event->tenant_id;
            foreach ($this->deliveries->fanOut($event) as $delivery) {
                DB::afterCommit(function () use ($tenant, $delivery): void {
                    try {
                        TenancyScope::runAs($tenant, fn () => $this->deliveries->attempt($delivery));
                    } catch (Throwable $e) {
                        report($e);
                    }
                });
            }
        });
    }
}
