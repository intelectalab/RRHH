<?php

namespace App\Modules\Recruiting\Infrastructure\Subscribers;

use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * ATS-4 · ATS-5 · Correos al candidato por el puerto de correo (regla 8): confirmación de recepción con su enlace de
 * seguimiento y los mensajes de etapa o de cierre. El correo y el enlace viajan cifrados en el evento. La
 * postulación interna no recibe confirmación por correo: el colaborador la ve en su portal.
 */
final class SendCandidateMessages implements DomainEventSubscriber
{
    public function __construct(private readonly IntegrationManager $integrations) {}

    public function consumerName(): string
    {
        return 'recruiting.send_candidate_messages';
    }

    public function handles(): array
    {
        return [DomainEventTypes::CANDIDATE_APPLIED, DomainEventTypes::CANDIDATE_MESSAGE_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            /** @var array<string, mixed> $p */
            $p = $event->payload;
            if (! isset($p['email_enc'])) {
                return;
            }
            $to = Crypt::decryptString((string) $p['email_enc']);
            $company = (string) (DB::table('current_tenant')->value('name') ?? '');
            if ($event->event_type === DomainEventTypes::CANDIDATE_APPLIED) {
                $link = rtrim((string) ($p['origin'] ?? ''), '/').'/empleos/seguimiento/'.urlencode(Crypt::decryptString((string) $p['token_enc']));
                $this->integrations->email()->send($to, (string) trans('recruiting.mail.received_subject', ['company' => $company]),
                    (string) trans('recruiting.mail.received_body', ['company' => $company, 'title' => (string) ($p['title'] ?? ''), 'link' => $link]));

                return;
            }
            $this->integrations->email()->send($to, (string) $p['subject'], (string) $p['body']);
        });
    }
}
