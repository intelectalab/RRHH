<?php

namespace App\Modules\Assets\Infrastructure\Models;

use App\Modules\Assets\Database\Factories\PpeItemFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla ppe_items. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class PpeItem extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PpeItemFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'ppe_items';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): PpeItemFactory
    {
        return PpeItemFactory::new();
    }
}
