<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla training_plan_items. Partida del plan anual (LMS-7, LMS-8).
 *
 * @property string $id
 * @property string $tenant_id
 */
class TrainingPlanItem extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'training_plan_items';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];
}
