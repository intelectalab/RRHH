<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\AttendanceDeviceFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla attendance_devices · Dispositivo de marcación (ASI-4, ASI-7): kiosko, reloj biométrico o conector por API. La credencial se guarda solo como hash.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property string $kind
 * @property string|null $site_id
 * @property string|null $integration_id
 * @property string|null $serial_number
 * @property string|null $device_token_hash
 * @property string|null $timezone
 * @property string $status
 * @property string $connector
 * @property mixed $last_sync_at
 * @property mixed $token_rotated_at
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendanceDevice extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AttendanceDeviceFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    public const KINDS = ['biometric_clock', 'kiosk', 'tablet', 'mobile', 'qr_station', 'api'];

    public const CONNECTORS = ['generic_csv', 'zk_attlog', 'api_json'];

    protected $hidden = ['device_token_hash'];

    protected $attributes = ['status' => 'active', 'connector' => 'api_json'];

    protected $table = 'attendance_devices';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['last_sync_at' => 'datetime', 'token_rotated_at' => 'datetime', 'lock_version' => 'integer'];

    protected static function newFactory(): AttendanceDeviceFactory
    {
        return AttendanceDeviceFactory::new();
    }
}
