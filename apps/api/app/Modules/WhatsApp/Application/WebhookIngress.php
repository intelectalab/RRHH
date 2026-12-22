<?php

namespace App\Modules\WhatsApp\Application;

use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppMessage;
use App\Shared\Exceptions\AyniException;
use App\Shared\Integrations\IntegrationManager;
use App\Shared\Integrations\Ports\WebhookEnvelope;
use App\Shared\Messaging\InboundMessage;
use App\Shared\Messaging\ProviderUpdates;
use App\Shared\Permissions\ModuleGate;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * WHA-1 · Entrada del webhook del proveedor de WhatsApp.
 *  - La organización sale del host (cada organización publica su propio webhook); sin organización, 404.
 *  - La firma se verifica con el secreto del canal de la organización y el adaptador del proveedor configurado; sin
 *    canal activo o con firma inválida, 400 (no se procesa nada).
 *  - Cada mensaje se procesa una sola vez: el id del proveedor es único por organización (un reintento del proveedor
 *    se reconoce como duplicado y no repite respuestas ni trámites).
 *  - Con el módulo WhatsApp apagado se acusa recibo sin procesar (regla 10: el servidor no entrega datos).
 *  - Mensajes de un número distinto del de la empresa configurada, o estados de entrega, se ignoran.
 */
final class WebhookIngress
{
    public const MODULE = 'whatsapp';

    public function __construct(
        private readonly ChannelSettings $settings,
        private readonly IntegrationManager $integrations,
        private readonly ModuleGate $modules,
        private readonly Contacts $contacts,
        private readonly ConversationEngine $engine,
        private readonly ProviderUpdates $deliveries,
    ) {}

    public function challenge(string $mode, string $token, string $challenge): string
    {
        $secret = TenancyScope::current() === null ? '' : $this->settings->webhookSecret();
        if ($mode !== 'subscribe' || $secret === '' || ! hash_equals($secret, $token) || preg_match('/^[A-Za-z0-9_-]{1,200}$/', $challenge) !== 1) {
            throw new AyniException('forbidden', 403, (string) trans('whatsapp.webhook.invalid_signature'));
        }

        return $challenge;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{received: int, processed: int, duplicates: int, ignored: int}
     */
    public function receive(string $rawBody, ?string $signature, array $payload): array
    {
        if (TenancyScope::current() === null) {
            throw new AyniException('not_found', 404);
        }
        $channel = $this->settings->activeChannel();
        $port = $this->integrations->messagingFor($channel?->provider === 'default' ? null : $channel?->provider);
        if ($channel === null || ! $port->verifyInboundSignature($rawBody, $signature, $this->settings->webhookSecret())) {
            throw new AyniException('invalid_signature', 400, (string) trans('whatsapp.webhook.invalid_signature'));
        }

        if ($port instanceof WebhookEnvelope) {
            $envelope = $port->open($payload);
            $this->deliveries->apply($envelope['statuses'], $envelope['templates']);
            $payload = ['messages' => $envelope['messages']];
        }
        $items = isset($payload['messages']) && is_array($payload['messages']) ? array_values($payload['messages']) : [$payload];
        $result = ['received' => count($items), 'processed' => 0, 'duplicates' => 0, 'ignored' => 0];
        if (! $this->modules->isEnabled(self::MODULE)) {
            $result['ignored'] = count($items);

            return $result;
        }
        $business = Contacts::normalize((string) $channel->sender_identity);
        foreach ($items as $item) {
            $message = is_array($item) ? $port->parseInbound($item) : null;
            $from = $message === null ? null : Contacts::normalize($message->from);
            $to = $message?->to === null ? null : Contacts::normalize($message->to);
            if ($message === null || $message->channel !== 'whatsapp' || $from === null || ($to !== null && $business !== null && $to !== $business)) {
                $result['ignored']++;

                continue;
            }
            $result[$this->process($message, $from) ? 'processed' : 'duplicates']++;
        }

        return $result;
    }

    private function process(InboundMessage $message, string $from): bool
    {
        if (WhatsAppMessage::query()->where('provider_message_id', $message->providerMessageId)->exists()) {
            return false;
        }
        try {
            return DB::transaction(function () use ($message, $from): bool {
                $contact = $this->contacts->findOrCreate($from);
                /** @var WhatsAppConversation $conversation */
                $conversation = WhatsAppConversation::query()->where('whatsapp_contact_id', $contact->id)->where('status', 'open')->lockForUpdate()->latest('created_at')->first()
                    ?? WhatsAppConversation::create(['whatsapp_contact_id' => $contact->id, 'status' => 'open']);
                WhatsAppMessage::create([
                    'whatsapp_conversation_id' => $conversation->id,
                    'direction' => 'inbound',
                    'kind' => $message->kind === InboundMessage::KIND_LOCATION ? 'location' : 'text',
                    'body_enc' => FieldCipher::encrypt($message->kind === InboundMessage::KIND_LOCATION
                        ? (string) json_encode(['latitude' => $message->latitude, 'longitude' => $message->longitude]) : $message->body),
                    'provider_message_id' => $message->providerMessageId,
                    'status' => 'delivered',
                    'occurred_at' => now(),
                ]);
                $this->engine->handle($contact, $conversation, $message);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return false; // El mismo mensaje llegó dos veces a la vez: lo procesó el otro.
        }
    }
}
