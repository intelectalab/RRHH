<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_device_user_maps · Identificador de un usuario del reloj → relación laboral (ASI-7).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $attendance_device_id
 * @property string $device_user_id
 * @property string $employment_id
 */
class AttendanceDeviceUserMap extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'attendance_device_user_maps';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['lock_version' => 'integer'];
}
