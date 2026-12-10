<?php

namespace App\Modules\Careers\Infrastructure\Models;

use App\Modules\Careers\Database\Factories\DevelopmentPlanActionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * CAR-1 · Acción de un plan de desarrollo (tabla development_plan_actions).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class DevelopmentPlanAction extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<DevelopmentPlanActionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'development_plan_actions';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): DevelopmentPlanActionFactory
    {
        return DevelopmentPlanActionFactory::new();
    }
}
