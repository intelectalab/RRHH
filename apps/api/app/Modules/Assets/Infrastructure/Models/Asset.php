<?php

namespace App\Modules\Assets\Infrastructure\Models;

use App\Modules\Assets\Database\Factories\AssetFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla assets. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Asset extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AssetFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'assets';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AssetFactory
    {
        return AssetFactory::new();
    }
}
