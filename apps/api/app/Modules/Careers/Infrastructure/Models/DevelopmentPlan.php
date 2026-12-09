<?php

namespace App\Modules\Careers\Infrastructure\Models;

use App\Modules\Careers\Database\Factories\DevelopmentPlanFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CAR-1 · Plan de desarrollo individual (tabla development_plans).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class DevelopmentPlan extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<DevelopmentPlanFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'development_plans';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): DevelopmentPlanFactory
    {
        return DevelopmentPlanFactory::new();
    }
}
