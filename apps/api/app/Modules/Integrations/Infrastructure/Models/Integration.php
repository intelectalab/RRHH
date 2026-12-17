<?php

namespace App\Modules\Integrations\Infrastructure\Models;

use App\Modules\Integrations\Database\Factories\IntegrationFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla integrations · Integración instalada por la organización (INT-1). Las credenciales se guardan cifradas y nunca
 * se serializan.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $connector_code
 * @property string $name
 * @property string|null $legal_entity_id
 * @property array<string, mixed>|null $config
 * @property string|null $credentials_enc
 * @property string $status
 * @property bool $use_fake_adapter
 * @property int $consecutive_failures
 * @property mixed $last_sync_at
 * @property string|null $last_error
 * @property mixed $last_test_at
 * @property bool|null $last_test_ok
 * @property string|null $paused_reason
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class Integration extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<IntegrationFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'integrations';

    protected $hidden = ['credentials_enc'];

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['config' => 'array', 'use_fake_adapter' => 'boolean', 'consecutive_failures' => 'integer', 'last_test_ok' => 'boolean',
        'last_sync_at' => 'datetime', 'last_test_at' => 'datetime', 'lock_version' => 'integer'];

    protected static function newFactory(): IntegrationFactory
    {
        return IntegrationFactory::new();
    }
}
