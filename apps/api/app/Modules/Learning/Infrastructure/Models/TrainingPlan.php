<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Modules\Learning\Database\Factories\TrainingPlanFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla training_plans. Plan anual de capacitación (LMS-7).
 *
 * @property string $id
 * @property string $tenant_id
 */
class TrainingPlan extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TrainingPlanFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'training_plans';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): TrainingPlanFactory
    {
        return TrainingPlanFactory::new();
    }
}
