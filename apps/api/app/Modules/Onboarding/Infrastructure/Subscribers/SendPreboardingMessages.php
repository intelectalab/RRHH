<?php

namespace App\Modules\Onboarding\Infrastructure\Subscribers;

use App\Shared\Integrations\IntegrationManager;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * ONB-1 · ONB-2 · Correos del pre-ingreso al correo personal del futuro colaborador por el puerto de correo
 * (regla 8): el enlace personal, el código de verificación y las observaciones de RRHH. Enlace, código y correo
 * viajan cifrados en el evento.
 */
final class SendPreboardingMessages implements DomainEventSubscriber
{
    public function __construct(private readonly IntegrationManager $integrations) {}

    public function consumerName(): string
    {
        return 'onboarding.send_preboarding_messages';
    }

    public function handles(): array
    {
        return [DomainEventTypes::PREBOARDING_INVITED, DomainEventTypes::PREBOARDING_CODE_REQUESTED, DomainEventTypes::PREBOARDING_OBSERVED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            /** @var array<string, mixed> $p */
            $p = $event->payload;
            $to = isset($p['email_enc']) ? Crypt::decryptString((string) $p['email_enc']) : '';
            if ($to === '') {
                return;
            }
            $company = (string) (DB::table('current_tenant')->value('name') ?? '');
            [$subject, $body] = match ($event->event_type) {
                DomainEventTypes::PREBOARDING_INVITED => [
                    (string) trans('onboarding.mail.invite_subject', ['company' => $company]),
                    (string) trans('onboarding.mail.invite_body', ['company' => $company,
                        'link' => rtrim((string) ($p['origin'] ?? ''), '/').'/preingreso/'.urlencode(Crypt::decryptString((string) $p['token_enc']))]),
                ],
                DomainEventTypes::PREBOARDING_CODE_REQUESTED => [
                    (string) trans('onboarding.mail.code_subject'),
                    (string) trans('onboarding.mail.code_body', ['code' => Crypt::decryptString((string) $p['code_enc']), 'minutes' => (int) ($p['minutes'] ?? 0)]),
                ],
                default => [
                    (string) trans('onboarding.mail.observed_subject', ['company' => $company]),
                    (string) trans('onboarding.mail.observed_body', ['reason' => (string) ($p['reason'] ?? '')]),
                ],
            };
            $this->integrations->email()->send($to, $subject, $body);
        });
    }
}
