<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\RetentionRunFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * PRI-6 · Corrida de retención (solo inserción). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class RetentionRun extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<RetentionRunFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'retention_runs';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): RetentionRunFactory
    {
        return RetentionRunFactory::new();
    }
}
