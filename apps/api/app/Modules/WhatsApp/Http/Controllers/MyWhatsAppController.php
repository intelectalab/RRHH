<?php

namespace App\Modules\WhatsApp\Http\Controllers;

use App\Modules\WhatsApp\Application\ChannelSettings;
use App\Modules\WhatsApp\Application\Contacts;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * WHA-1 · El colaborador ve su número vinculado (solo los últimos cuatro dígitos) y lo desvincula desde el portal
 * (pérdida o cambio de teléfono). Desvincular sin número vinculado: 409.
 */
final class MyWhatsAppController
{
    public function __construct(private readonly Contacts $contacts, private readonly ChannelSettings $settings) {}

    public function show(Request $request): JsonResponse
    {
        $contact = WhatsAppContact::query()->where('user_id', $this->userId($request))->where('status', WhatsAppContact::LINKED)->first();
        $channel = $this->settings->activeChannel();

        return response()->json(['data' => [
            'linked' => $contact !== null,
            'contact' => $contact === null ? null : $this->contacts->present($contact),
            'channel_enabled' => $channel !== null,
            'business_number' => $channel?->sender_identity,
            'allowed_actions' => $contact === null ? [] : ['unlink'],
        ]]);
    }

    public function unlink(Request $request): JsonResponse
    {
        $contact = $this->contacts->unlinkOwn($this->userId($request));

        return response()->json(['data' => ['linked' => false, 'contact' => $this->contacts->present($contact), 'allowed_actions' => []]]);
    }

    private function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }
}
