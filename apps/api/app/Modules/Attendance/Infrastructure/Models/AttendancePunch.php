<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\AttendancePunchFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_punches · Marcación inalterable (ASI-1, RN-ASI-01): solo inserción; una corrección o anulación es otra fila que apunta a la original. Sin updated_at.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property mixed $punched_at
 * @property string $kind
 * @property string $method
 * @property string|null $attendance_device_id
 * @property string|null $site_id
 * @property string|null $registered_by_user_id
 * @property bool $is_offline
 * @property mixed $device_recorded_at
 * @property string|null $client_id
 * @property string $entry_type
 * @property string|null $corrects_punch_id
 * @property string|null $correction_reason
 * @property string|null $ip
 * @property mixed $observations
 * @property bool $is_duplicate
 * @property string|null $source_ref
 * @property string|null $latitude
 * @property string|null $longitude
 * @property string|null $accuracy_m
 * @property string|null $geofence_id
 * @property bool|null $within_geofence
 * @property string|null $selfie_file_id
 * @property string|null $liveness_score
 * @property mixed $created_at
 */
class AttendancePunch extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AttendancePunchFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    public const KINDS = ['in', 'out', 'break_start', 'break_end'];

    public const METHODS = ['web', 'app', 'qr', 'kiosk', 'pin', 'biometric', 'crew', 'api', 'import', 'manual', 'whatsapp'];

    protected $table = 'attendance_punches';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['punched_at' => 'datetime', 'device_recorded_at' => 'datetime', 'is_offline' => 'boolean', 'is_duplicate' => 'boolean', 'within_geofence' => 'boolean'];

    protected static function newFactory(): AttendancePunchFactory
    {
        return AttendancePunchFactory::new();
    }
}
