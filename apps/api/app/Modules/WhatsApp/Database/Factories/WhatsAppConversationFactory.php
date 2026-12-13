<?php

namespace App\Modules\WhatsApp\Database\Factories;

use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppConversation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * WHA-2 · Conversación derivada a RRHH.
 *
 * @extends Factory<WhatsAppConversation>
 */
class WhatsAppConversationFactory extends Factory
{
    protected $model = WhatsAppConversation::class;

    public function definition(): array
    {
        return ['whatsapp_contact_id' => fn (): string => (string) WhatsAppContact::factory()->create()->id, 'status' => 'open',
            'handoff_requested_at' => now(), 'context' => ['reason' => 'requested'], 'last_message_at' => now()];
    }
}
