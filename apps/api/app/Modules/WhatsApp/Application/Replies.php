<?php

namespace App\Modules\WhatsApp\Application;

use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppMessage;
use App\Shared\Outbox\Contracts\OutboxWriter;
use App\Shared\Outbox\DomainEventTypes;
use App\Shared\Security\FieldCipher;

/**
 * WHA-2 · Respuestas de la conversación (regla 8): el mensaje saliente queda en whatsapp_messages con el texto
 * cifrado y su envío sale por el outbox en la misma transacción que el paso de la conversación; el suscriptor lo
 * entrega con el adaptador del proveedor usando el id del mensaje como referencia (no se envía dos veces).
 */
final class Replies
{
    public function __construct(private readonly OutboxWriter $outbox) {}

    public function queue(WhatsAppConversation $conversation, string $text, ?string $actionType = null, ?string $actionRef = null): WhatsAppMessage
    {
        $message = WhatsAppMessage::create([
            'whatsapp_conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'kind' => 'text',
            'body_enc' => FieldCipher::encrypt($text),
            'status' => 'queued',
            'action_type' => $actionType,
            'action_ref' => $actionRef,
            'occurred_at' => now(),
        ]);
        $event = $this->outbox->record(DomainEventTypes::WHATSAPP_REPLY_REQUESTED, 'whatsapp_message', $message->id, ['message_id' => $message->id]);
        $this->outbox->deliverSoon($event);

        return $message;
    }
}
