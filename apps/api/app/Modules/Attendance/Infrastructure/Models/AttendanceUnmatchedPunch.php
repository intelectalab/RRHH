<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\AttendanceUnmatchedPunchFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_unmatched_punches · Bandeja de marcas de reloj con identificador sin mapear (ASI-7).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $attendance_device_id
 * @property string $device_user_id
 * @property mixed $punched_at
 * @property string|null $kind
 * @property string $source
 * @property string|null $client_id
 * @property string $status
 * @property string|null $resolved_employment_id
 * @property string|null $resolved_punch_id
 * @property string|null $resolved_by_user_id
 * @property mixed $resolved_at
 */
class AttendanceUnmatchedPunch extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AttendanceUnmatchedPunchFactory> */
    use HasFactory;

    use HasUuids;

    protected $attributes = ['status' => 'pending'];

    protected $table = 'attendance_unmatched_punches';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['punched_at' => 'datetime', 'raw_payload' => 'array', 'resolved_at' => 'datetime', 'lock_version' => 'integer'];

    protected static function newFactory(): AttendanceUnmatchedPunchFactory
    {
        return AttendanceUnmatchedPunchFactory::new();
    }
}
