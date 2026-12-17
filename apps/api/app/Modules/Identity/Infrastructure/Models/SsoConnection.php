<?php

namespace App\Modules\Identity\Infrastructure\Models;

use App\Modules\Identity\Database\Factories\SsoConnectionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla sso_connections · Conexión de inicio de sesión único por SAML u OIDC (INT-5). El secreto se guarda cifrado.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $protocol
 * @property string|null $issuer
 * @property string|null $metadata_url
 * @property string|null $client_id
 * @property string|null $client_secret_enc
 * @property string|null $certificate
 * @property bool $auto_provision
 * @property bool $enforced
 * @property string|null $default_role_id
 * @property string $status
 * @property mixed $last_directory_sync_at
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class SsoConnection extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SsoConnectionFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'sso_connections';

    protected $hidden = ['client_secret_enc'];

    protected $guarded = ['id', 'tenant_id', 'lock_version', 'domains', 'group_role_map'];

    protected $casts = ['auto_provision' => 'boolean', 'enforced' => 'boolean', 'last_directory_sync_at' => 'datetime', 'lock_version' => 'integer'];

    protected static function newFactory(): SsoConnectionFactory
    {
        return SsoConnectionFactory::new();
    }
}
