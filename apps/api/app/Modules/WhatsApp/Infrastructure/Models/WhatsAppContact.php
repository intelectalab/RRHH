<?php

namespace App\Modules\WhatsApp\Infrastructure\Models;

use App\Modules\WhatsApp\Database\Factories\WhatsAppContactFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * WHA-1 · Número de WhatsApp de una persona (whatsapp_contacts). Solo se guarda cifrado y con índice ciego.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $person_id
 * @property string|null $user_id
 * @property string $phone_hash
 * @property string $phone_enc
 * @property string $status
 * @property Carbon|null $opted_in_at
 * @property Carbon|null $verified_at
 * @property Carbon|null $revoked_at
 * @property string|null $revoke_reason
 * @property string|null $revoked_by_user_id
 * @property Carbon|null $created_at
 */
class WhatsAppContact extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<WhatsAppContactFactory> */
    use HasFactory;

    use HasUuids;

    public const PENDING = 'pending';

    public const LINKED = 'linked';

    public const REVOKED = 'revoked';

    protected $table = 'whatsapp_contacts';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $hidden = ['phone_enc', 'phone_hash'];

    protected $casts = ['opted_in_at' => 'datetime', 'opted_out_at' => 'datetime', 'verified_at' => 'datetime', 'revoked_at' => 'datetime'];

    protected static function newFactory(): WhatsAppContactFactory
    {
        return WhatsAppContactFactory::new();
    }
}
