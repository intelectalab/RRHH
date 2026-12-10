<?php

namespace App\Modules\Surveys\Infrastructure\Models;

use App\Modules\Surveys\Database\Factories\ActionPlanFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla survey_action_plans. Plan de acción derivado de los resultados (ENC-7)
 *
 * @property string $id
 * @property string $tenant_id
 */
class ActionPlan extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ActionPlanFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'survey_action_plans';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): ActionPlanFactory
    {
        return ActionPlanFactory::new();
    }
}
