<?php

namespace App\Modules\Assets\Infrastructure\Models;

use App\Modules\Assets\Database\Factories\AssetCategoryFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla asset_categories. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class AssetCategory extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AssetCategoryFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'asset_categories';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AssetCategoryFactory
    {
        return AssetCategoryFactory::new();
    }
}
