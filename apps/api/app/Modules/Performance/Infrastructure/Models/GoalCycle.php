<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\GoalCycleFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * OKR-1 · Ciclo de objetivos (tabla goal_cycles).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $name
 * @property mixed $starts_on
 * @property mixed $ends_on
 * @property mixed $definition_ends_on
 * @property mixed $checkin_frequency_days
 * @property mixed $requires_approval
 * @property mixed $uses_weights
 * @property mixed $status
 * @property mixed $closed_at
 * @property mixed $closed_by_user_id
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class GoalCycle extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<GoalCycleFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'goal_cycles';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): GoalCycleFactory
    {
        return GoalCycleFactory::new();
    }
}
