<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\AttendanceCrewFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla attendance_crews · Cuadrilla de campo (ASI-5) con su supervisor, sede y punto de trabajo (geocerca).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string $supervisor_employment_id
 * @property string|null $site_id
 * @property string|null $geofence_id
 * @property string $status
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendanceCrew extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AttendanceCrewFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'attendance_crews';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): AttendanceCrewFactory
    {
        return AttendanceCrewFactory::new();
    }
}
