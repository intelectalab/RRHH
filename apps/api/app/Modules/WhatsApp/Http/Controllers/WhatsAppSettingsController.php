<?php

namespace App\Modules\WhatsApp\Http\Controllers;

use App\Modules\WhatsApp\Application\ChannelSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * WHA-1 · WHA-2 · Configuración del canal de WhatsApp de la organización (integrations.whatsapp.view / update).
 * Los secretos se escriben pero nunca se leen: la respuesta solo dice si están puestos.
 */
final class WhatsAppSettingsController
{
    public function __construct(private readonly ChannelSettings $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->settings->show()]);
    }

    /** WHA-1 · Probar las credenciales y conectar el número con Meta. */
    public function connect(): JsonResponse
    {
        return response()->json(['data' => $this->settings->connect()]);
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'provider' => ['sometimes', 'string', Rule::in($this->settings->providers())],
            'business_number' => ['sometimes', 'nullable', 'string', 'regex:/^\+[1-9]\d{6,14}$/'],
            'webhook_secret' => ['sometimes', 'nullable', 'string', 'min:16', 'max:200'],
            'phone_number_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5,30}$/'],
            'business_account_id' => ['sometimes', 'nullable', 'string', 'regex:/^\d{5,30}$/'],
            'access_token' => ['sometimes', 'nullable', 'string', 'min:8', 'max:2000'],
            'allowed_actions' => ['sometimes', 'array'],
            'allowed_actions.*' => ['string', Rule::in(['boleta', 'vacaciones', 'constancia', 'marcacion'])],
            'document_delivery' => ['sometimes', Rule::in(['link', 'portal'])],
            'step_up_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'session_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
            'link_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
        ]);
        if (isset($input['allowed_actions'])) {
            $input['allowed_actions'] = array_values(array_unique($input['allowed_actions']));
        }

        return response()->json(['data' => $this->settings->update($input)]);
    }
}
