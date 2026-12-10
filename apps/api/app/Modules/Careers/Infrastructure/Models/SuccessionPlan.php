<?php

namespace App\Modules\Careers\Infrastructure\Models;

use App\Modules\Careers\Database\Factories\SuccessionPlanFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CAR-4 · Plan de sucesión de una posición crítica (tabla succession_plans).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SuccessionPlan extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SuccessionPlanFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'succession_plans';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SuccessionPlanFactory
    {
        return SuccessionPlanFactory::new();
    }
}
