<?php

namespace App\Modules\WhatsApp\Http\Controllers;

use App\Modules\WhatsApp\Application\WebhookIngress;
use App\Shared\Exceptions\AyniException;
use App\Shared\Messaging\HubSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * WHA-1 · Webhook del proveedor de WhatsApp: sin sesión de usuario, organización por el host y firma verificada con el
 * secreto del canal (400 si no coincide). Responde rápido con el conteo; las respuestas salen por el outbox.
 */
final class WhatsAppWebhookController
{
    public function __construct(private readonly WebhookIngress $ingress) {}

    /** WHA-1 · Meta comprueba la dirección con el token de verificación de la organización y espera su desafío de vuelta. */
    public function verify(Request $request): Response
    {
        // PHP cambia el punto por guion bajo: hub.verify_token llega como hub_verify_token.
        $challenge = $this->ingress->challenge((string) $request->query('hub_mode'), (string) $request->query('hub_verify_token'), (string) $request->query('hub_challenge'));

        return response($challenge, 200, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request): JsonResponse
    {
        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload)) {
            throw new AyniException('validation_failed', 422, (string) trans('whatsapp.webhook.invalid_payload'));
        }

        return response()->json(['data' => $this->ingress->receive($request->getContent(), $request->header(HubSignature::HEADER), $payload)]);
    }
}
