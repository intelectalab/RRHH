<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_incidents · Incidencia de asistencia (ASI-8, ASI-9): una por trabajador, fecha y tipo.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property string|null $attendance_day_id
 * @property mixed $work_date
 * @property string $kind
 * @property int|null $minutes
 * @property string $status
 * @property string|null $justification
 * @property string|null $resolved_by_user_id
 * @property mixed $resolved_at
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendanceIncident extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'attendance_incidents';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [];
}
