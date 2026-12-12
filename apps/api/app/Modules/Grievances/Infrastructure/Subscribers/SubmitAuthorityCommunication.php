<?php

namespace App\Modules\Grievances\Infrastructure\Subscribers;

use App\Modules\Grievances\Domain\Ports\LaborAuthorityGateway;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * DEN-8 · La comunicación preparada sale hacia la autoridad por su puerto, fuera de la transacción del caso. Si el
 * adaptador la presenta, se guarda la referencia; la comunicación sigue pendiente del cargo. Idempotente: con la
 * referencia ya guardada no se vuelve a presentar.
 */
final class SubmitAuthorityCommunication implements DomainEventSubscriber
{
    public function __construct(private readonly LaborAuthorityGateway $gateway) {}

    public function consumerName(): string
    {
        return 'grievances.authority_communication';
    }

    public function handles(): array
    {
        return [DomainEventTypes::GRIEVANCE_AUTHORITY_COMMUNICATION_PREPARED];
    }

    public function handle(OutboxEvent $event): void
    {
        $id = (string) ($event->payload['communication_id'] ?? '');
        if ($id === '') {
            return;
        }
        TenancyScope::runAs($event->tenant_id, function () use ($id, $event): void {
            $row = DB::table('authority_communications')->where('id', $id)->first();
            if ($row === null || $row->receipt_reference !== null || $row->status !== 'pending') {
                return;
            }
            $result = $this->gateway->submit(['communication_id' => $id, 'kind' => (string) $row->kind, 'legal_entity_id' => (string) $row->legal_entity_id,
                'due_on' => isset($event->payload['due_on']) && is_string($event->payload['due_on']) ? $event->payload['due_on'] : null]);
            if ($result !== null) {
                DB::table('authority_communications')->where('id', $id)->update(['channel' => $result['channel'], 'receipt_reference' => $result['reference'], 'updated_at' => now()]);
            }
        });
    }
}
