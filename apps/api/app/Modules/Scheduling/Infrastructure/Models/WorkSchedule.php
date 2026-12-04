<?php

namespace App\Modules\Scheduling\Infrastructure\Models;

use App\Modules\Scheduling\Database\Factories\WorkScheduleFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Tabla work_schedules · TUR-1 · Jornada y horario reutilizable (fijo, flexible con franja de entrada, rotativo, por turnos o atípico); sus días están en work_schedule_days.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property string $kind
 * @property string $weekly_hours
 * @property int $tolerance_minutes
 * @property int $break_minutes
 * @property bool $break_is_paid
 * @property string|null $holiday_calendar_id
 * @property bool $is_night
 * @property int|null $cycle_days
 * @property int|null $flex_window_minutes
 * @property string $status
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class WorkSchedule extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<WorkScheduleFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'work_schedules';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $attributes = ['status' => 'active', 'kind' => 'fixed'];

    protected $casts = ['tolerance_minutes' => 'integer', 'break_minutes' => 'integer', 'break_is_paid' => 'boolean', 'is_night' => 'boolean', 'cycle_days' => 'integer', 'flex_window_minutes' => 'integer', 'archived_at' => 'datetime', 'lock_version' => 'integer'];

    protected static function newFactory(): WorkScheduleFactory
    {
        return WorkScheduleFactory::new();
    }
}
