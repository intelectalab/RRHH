<?php

namespace App\Modules\WhatsApp\Infrastructure\Subscribers;

use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppMessage;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Messaging\OutboundMessage;
use App\Shared\Outbox\Contracts\DomainEventSubscriber;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Outbox\Models\OutboxEvent;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * WHA-2 · Envía la respuesta de la conversación por el adaptador del proveedor del canal (regla 8). Es un mensaje de
 * sesión (dentro de la ventana que abrió el colaborador al escribir), sin plantilla. La referencia al proveedor es el
 * id del mensaje: un evento reprocesado no envía dos veces, y un mensaje ya enviado se salta. Si el proveedor falla,
 * el mensaje queda «failed» con el error y el outbox reintenta.
 */
final class SendWhatsAppReply implements DomainEventSubscriber
{
    public function __construct(private readonly IntegrationManager $integrations) {}

    public function consumerName(): string
    {
        return 'whatsapp.send_reply';
    }

    public function handles(): array
    {
        return [DomainEventTypes::WHATSAPP_REPLY_REQUESTED];
    }

    public function handle(OutboxEvent $event): void
    {
        TenancyScope::runAs($event->tenant_id, function () use ($event): void {
            /** @var WhatsAppMessage|null $message */
            $message = WhatsAppMessage::query()->whereKey((string) ($event->payload['message_id'] ?? ''))->lockForUpdate()->first();
            if ($message === null || $message->direction !== 'outbound' || ! in_array($message->status, ['queued', 'failed'], true)) {
                return;
            }
            $conversation = WhatsAppConversation::query()->find($message->whatsapp_conversation_id);
            $contact = $conversation === null ? null : WhatsAppContact::query()->find($conversation->whatsapp_contact_id);
            if (! $contact instanceof WhatsAppContact || $message->body_enc === null) {
                return;
            }
            $provider = DB::table('message_channels')->where('channel', 'whatsapp')->where('status', 'active')->orderBy('created_at')->value('provider');
            $port = $this->integrations->messagingFor($provider === 'default' ? null : (is_string($provider) ? $provider : null));
            try {
                $id = $port->send(new OutboundMessage('whatsapp', FieldCipher::decrypt($contact->phone_enc), FieldCipher::decrypt($message->body_enc), $message->id));
                $message->forceFill(['status' => 'sent', 'provider_message_id' => $id, 'error' => null])->save();
            } catch (Throwable $e) {
                $message->forceFill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)])->save();

                throw $e;
            }
        });
    }
}
