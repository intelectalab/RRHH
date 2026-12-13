<?php

namespace App\Modules\WhatsApp\Http\Controllers;

use App\Modules\WhatsApp\Application\WebhookIngress;
use App\Shared\Exceptions\AyniException;
use App\Shared\Messaging\HubSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * WHA-1 · Webhook del proveedor de WhatsApp: sin sesión de usuario, organización por el host y firma verificada con el
 * secreto del canal (400 si no coincide). Responde rápido con el conteo; las respuestas salen por el outbox.
 */
final class WhatsAppWebhookController
{
    public function __construct(private readonly WebhookIngress $ingress) {}

    public function receive(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            throw new AyniException('validation_failed', 422, (string) trans('whatsapp.webhook.invalid_payload'));
        }

        return response()->json(['data' => $this->ingress->receive($request->getContent(), $request->header(HubSignature::HEADER), $payload)]);
    }
}
