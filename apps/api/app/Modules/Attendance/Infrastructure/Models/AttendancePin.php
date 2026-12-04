<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_pins · PIN de kiosko (ASI-4): solo el hash; se bloquea tras intentos fallidos.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property string $pin_hash
 * @property int $failed_attempts
 * @property mixed $locked_until
 * @property mixed $set_at
 */
class AttendancePin extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $hidden = ['pin_hash'];

    protected $table = 'attendance_pins';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['failed_attempts' => 'integer', 'locked_until' => 'datetime', 'set_at' => 'datetime', 'lock_version' => 'integer'];
}
