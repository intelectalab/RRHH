<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\AttendanceDayFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_days · Día de asistencia calculado (ASI-8): se rehace al cambiar marcas, turnos o ausencias.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property mixed $work_date
 * @property string|null $shift_id
 * @property int|null $scheduled_minutes
 * @property int $worked_minutes
 * @property int $break_minutes
 * @property int $late_minutes
 * @property int $early_leave_minutes
 * @property int $overtime_minutes
 * @property int $overtime_tier1_minutes
 * @property int $overtime_tier2_minutes
 * @property int $night_minutes
 * @property bool $holiday_worked
 * @property bool $rest_day_worked
 * @property string $status
 * @property string|null $absence_request_id
 * @property string|null $payroll_period_id
 * @property bool $is_locked
 * @property mixed $computed_at
 * @property string|null $site_id
 * @property mixed $first_in_at
 * @property mixed $last_out_at
 * @property bool $is_exempt
 * @property string|null $inputs_hash
 * @property array<string, mixed>|null $detail
 * @property string|null $period_closing_id
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendanceDay extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AttendanceDayFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'attendance_days';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['detail' => 'array', 'holiday_worked' => 'boolean', 'rest_day_worked' => 'boolean', 'is_locked' => 'boolean', 'is_exempt' => 'boolean'];

    protected static function newFactory(): AttendanceDayFactory
    {
        return AttendanceDayFactory::new();
    }
}
