<?php

namespace App\Modules\Partners\Infrastructure\Models;

use App\Modules\Partners\Database\Factories\PartnerAccessGrantFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * EST-2 · Autorización de la organización a un estudio contable: con qué rol y sobre qué empresa actúa; revocable.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $partner_firm_id
 * @property string $role_id
 * @property string $firm_name
 */
class PartnerAccessGrant extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PartnerAccessGrantFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'partner_access_grants';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['granted_at' => 'datetime', 'revoked_at' => 'datetime'];

    protected static function newFactory(): PartnerAccessGrantFactory
    {
        return PartnerAccessGrantFactory::new();
    }
}
