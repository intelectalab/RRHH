<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_period_closings · Cierre de la asistencia de un periodo de planilla (ASI-8, RN-ASI-13).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $payroll_period_id
 * @property mixed $period_from
 * @property mixed $period_to
 * @property string $status
 * @property string|null $closed_by_user_id
 * @property mixed $closed_at
 * @property string|null $reopened_by_user_id
 * @property mixed $reopened_at
 * @property string|null $reopen_reason
 * @property int $days_locked
 * @property int $open_incidents
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendancePeriodClosing extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'attendance_period_closings';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [];
}
