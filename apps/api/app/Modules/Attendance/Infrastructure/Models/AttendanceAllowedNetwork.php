<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\AttendanceAllowedNetworkFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla attendance_allowed_networks · Red permitida para la marcación web (ASI-2): por empresa o sede, en notación CIDR.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string|null $legal_entity_id
 * @property string|null $site_id
 * @property string $name
 * @property string $cidr
 * @property bool $is_active
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendanceAllowedNetwork extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AttendanceAllowedNetworkFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'attendance_allowed_networks';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['is_active' => 'boolean'];

    protected static function newFactory(): AttendanceAllowedNetworkFactory
    {
        return AttendanceAllowedNetworkFactory::new();
    }
}
