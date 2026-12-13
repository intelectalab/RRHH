<?php

namespace App\Modules\WhatsApp\Infrastructure\Subscribers;

use App\Modules\WhatsApp\Application\Contacts;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;

/**
 * WHA-1 · RN-WHA-06 · Al hacerse efectivo el cese, el número de WhatsApp de la persona se revoca, salvo que siga con
 * otra relación vigente en la organización. Idempotente: un número ya revocado no cambia.
 */
final class RevokeWhatsAppOnTermination implements DomainEventSubscriber
{
    public function __construct(private readonly Contacts $contacts) {}

    public function consumerName(): string
    {
        return 'whatsapp.revoke_on_termination';
    }

    public function handles(): array
    {
        return [DomainEventTypes::EMPLOYEE_TERMINATED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            $employment = (string) ($event->payload['employment_id'] ?? $event->payload['employee_id'] ?? '');
            $person = (string) ($event->payload['person_id'] ?? DB::table('employments')->where('id', $employment)->value('person_id') ?? '');
            if ($person === '') {
                return;
            }
            $others = DB::table('employments')->where('person_id', $person)->where('id', '!=', $employment)->whereNull('deleted_at')
                ->whereIn('status', ['active', 'suspended', 'terminating'])->exists();
            if (! $others) {
                DB::transaction(fn () => $this->contacts->revokeForPerson($person, 'employment_ended'));
            }
        });
    }
}
