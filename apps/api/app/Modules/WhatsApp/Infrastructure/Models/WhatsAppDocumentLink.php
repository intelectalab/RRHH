<?php

namespace App\Modules\WhatsApp\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * WHA-3 · Enlace de un solo uso a una boleta o constancia (whatsapp_document_links): solo el hash del token.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $whatsapp_contact_id
 * @property string $user_id
 * @property string $kind
 * @property string $ref_id
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property string|null $used_ip
 */
class WhatsAppDocumentLink extends Model
{
    use BelongsToTenant;
    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'whatsapp_document_links';

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['token_hash'];

    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime'];
}
