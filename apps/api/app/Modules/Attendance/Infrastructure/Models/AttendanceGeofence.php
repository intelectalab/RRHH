<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\AttendanceGeofenceFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla attendance_geofences · Geocerca para marcar desde la app (ASI-3): de una sede o punto de trabajo sin sede
 * que se asigna a una cuadrilla. Archivar es is_active = false (acción archive).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $site_id
 * @property string $name
 * @property string $latitude
 * @property string $longitude
 * @property int $radius_m
 * @property bool $is_active
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendanceGeofence extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AttendanceGeofenceFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'attendance_geofences';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['is_active' => 'boolean', 'radius_m' => 'integer'];

    protected static function newFactory(): AttendanceGeofenceFactory
    {
        return AttendanceGeofenceFactory::new();
    }
}
