<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\ObjectiveFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * OKR-1 · Objetivo corporativo, de unidad o individual (tabla goals, ME-27).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $goal_cycle_id
 * @property mixed $parent_goal_id
 * @property mixed $level
 * @property mixed $org_unit_id
 * @property mixed $owner_employment_id
 * @property mixed $title
 * @property mixed $description
 * @property mixed $weight
 * @property mixed $progress_pct
 * @property mixed $status
 * @property mixed $starts_on
 * @property mixed $due_on
 * @property mixed $visibility
 * @property mixed $approved_by_user_id
 * @property mixed $approved_at
 * @property mixed $return_reason
 * @property mixed $last_checkin_on
 * @property mixed $confidence
 * @property mixed $final_score
 * @property mixed $closing_comment
 * @property mixed $closed_at
 * @property mixed $cancel_reason
 * @property mixed $stale_reminded_on
 * @property mixed $revision
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class Objective extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ObjectiveFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'goals';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): ObjectiveFactory
    {
        return ObjectiveFactory::new();
    }
}
