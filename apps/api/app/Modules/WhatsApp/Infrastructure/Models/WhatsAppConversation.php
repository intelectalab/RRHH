<?php

namespace App\Modules\WhatsApp\Infrastructure\Models;

use App\Modules\WhatsApp\Database\Factories\WhatsAppConversationFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * WHA-2 · Conversación de autoservicio: el paso del menú en curso, la última reverificación y la derivación a RRHH.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $whatsapp_contact_id
 * @property string $status
 * @property string|null $intent
 * @property array<string, mixed>|null $context
 * @property Carbon|null $last_message_at
 * @property Carbon|null $step_up_at
 * @property Carbon|null $handoff_requested_at
 * @property int $failed_attempts
 * @property Carbon|null $created_at
 */
class WhatsAppConversation extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<WhatsAppConversationFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'whatsapp_conversations';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['status' => 'open', 'failed_attempts' => 0];

    protected $casts = ['context' => 'array', 'last_message_at' => 'datetime', 'session_expires_at' => 'datetime', 'step_up_at' => 'datetime',
        'handoff_requested_at' => 'datetime', 'failed_attempts' => 'integer'];

    protected static function newFactory(): WhatsAppConversationFactory
    {
        return WhatsAppConversationFactory::new();
    }
}
