<?php

namespace App\Modules\WhatsApp\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Mensaje de la conversación (whatsapp_messages): el texto va cifrado; action_type y action_ref apuntan al trámite
 * que ejecutó (solicitud de vacaciones, marca, enlace a un documento).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $whatsapp_conversation_id
 * @property string $direction
 * @property string $kind
 * @property string|null $body_enc
 * @property string|null $provider_message_id
 * @property string $status
 * @property string|null $action_type
 * @property string|null $action_ref
 * @property string|null $error
 * @property Carbon $occurred_at
 */
class WhatsAppMessage extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'whatsapp_messages';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['body_enc'];

    protected $casts = ['occurred_at' => 'datetime'];
}
