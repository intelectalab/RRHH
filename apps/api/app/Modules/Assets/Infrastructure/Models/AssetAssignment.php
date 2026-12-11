<?php

namespace App\Modules\Assets\Infrastructure\Models;

use App\Modules\Assets\Database\Factories\AssetAssignmentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla asset_assignments. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class AssetAssignment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AssetAssignmentFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'asset_assignments';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AssetAssignmentFactory
    {
        return AssetAssignmentFactory::new();
    }
}
