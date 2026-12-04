<?php

namespace App\Modules\Scheduling\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla work_schedule_days · TUR-1 · Un día del ciclo del horario (1 = lunes … 7 = domingo en los horarios semanales).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $work_schedule_id
 * @property int $day_index
 * @property bool $is_working
 * @property string|null $start_time
 * @property string|null $end_time
 * @property string|null $break_start
 * @property string|null $break_end
 * @property bool $crosses_midnight
 * @property int|null $expected_minutes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WorkScheduleDay extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'work_schedule_days';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['is_working' => true];

    protected $casts = ['day_index' => 'integer', 'is_working' => 'boolean', 'crosses_midnight' => 'boolean', 'expected_minutes' => 'integer'];
}
