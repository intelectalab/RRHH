<?php

namespace App\Modules\Organization\Infrastructure\Subscribers;

use App\Modules\Organization\Application\PositionService;
use App\Modules\Organization\Infrastructure\Models\Position;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;

/**
 * ATS-1 · ME-05 · Publicar la vacante pone su posición «En reclutamiento»; cancelarla la devuelve a vacante. Cubrirla
 * no toca la posición: la ocupa el ingreso del contratado (POS-2). Idempotente por estado de la posición.
 */
final class PositionRecruitmentFromRequisitions implements DomainEventSubscriber
{
    public function __construct(private readonly PositionService $positions) {}

    public function consumerName(): string
    {
        return 'organization.position_recruitment';
    }

    public function handles(): array
    {
        return [DomainEventTypes::REQUISITION_PUBLISHED, DomainEventTypes::REQUISITION_CLOSED];
    }

    public function handle(OutboxEvent $event): void
    {
        $positionId = $event->payload['position_id'] ?? null;
        if (! is_string($positionId) || $positionId === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($event, $positionId): void {
            $position = Position::query()->find($positionId);
            if (! $position instanceof Position) {
                return;
            }
            if ($event->event_type === DomainEventTypes::REQUISITION_PUBLISHED && in_array($position->status, ['approved', 'open'], true)) {
                $this->positions->transition($position, 'open-recruitment', null, null, null);
            } elseif ($event->event_type === DomainEventTypes::REQUISITION_CLOSED && ($event->payload['status'] ?? null) === 'cancelled' && $position->status === 'recruiting') {
                $this->positions->transition($position, 'cancel-recruitment', null, null, null);
            }
        });
    }
}
