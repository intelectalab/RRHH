<?php

namespace App\Modules\Scheduling\Infrastructure\Models;

use App\Modules\Scheduling\Database\Factories\ShiftAssignmentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla shift_assignments · TUR-4 · Turno (o descanso) de un trabajador en una fecha. Solo lo publicado rige para asistencia (RN-TUR-04).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property string $work_date
 * @property string|null $shift_id
 * @property bool $is_rest_day
 * @property string|null $site_id
 * @property string|null $shift_pattern_id
 * @property string $status
 * @property string|null $assigned_by_user_id
 * @property string|null $notes
 * @property Carbon|null $published_at
 * @property string|null $published_by_user_id
 * @property Carbon|null $changed_at
 * @property int $lock_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShiftAssignment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ShiftAssignmentFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'shift_assignments';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $attributes = ['status' => 'planned', 'is_rest_day' => false];

    protected $casts = ['is_rest_day' => 'boolean', 'published_at' => 'datetime', 'changed_at' => 'datetime', 'lock_version' => 'integer'];

    protected static function newFactory(): ShiftAssignmentFactory
    {
        return ShiftAssignmentFactory::new();
    }
}
