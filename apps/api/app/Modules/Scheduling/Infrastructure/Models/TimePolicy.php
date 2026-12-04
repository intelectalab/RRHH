<?php

namespace App\Modules\Scheduling\Infrastructure\Models;

use App\Modules\Scheduling\Database\Factories\TimePolicyFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Tabla time_policies · TUR-2 · Política de tiempo de un nivel (organización, empresa, sede o unidad) con vigencia: cambiarla es cerrar la versión vigente e insertar otra.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $name
 * @property string|null $legal_entity_id
 * @property string|null $site_id
 * @property string|null $org_unit_id
 * @property int|null $tolerance_minutes
 * @property int|null $rounding_minutes
 * @property bool $overtime_requires_approval
 * @property string $overtime_compensation
 * @property int|null $time_bank_expiry_days
 * @property string|null $night_start
 * @property string|null $night_end
 * @property int|null $min_overtime_minutes
 * @property string|null $allowed_punch_methods
 * @property bool $require_geofence
 * @property bool $require_selfie
 * @property bool $offline_allowed
 * @property string|null $work_schedule_id
 * @property string $limits_mode
 * @property int|null $min_coverage
 * @property string $valid_from
 * @property string|null $valid_to
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class TimePolicy extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TimePolicyFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'time_policies';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $attributes = ['limits_mode' => 'warn', 'overtime_requires_approval' => true, 'overtime_compensation' => 'pay', 'require_geofence' => false, 'require_selfie' => false, 'offline_allowed' => true];

    protected $casts = ['tolerance_minutes' => 'integer', 'rounding_minutes' => 'integer', 'overtime_requires_approval' => 'boolean', 'time_bank_expiry_days' => 'integer', 'min_overtime_minutes' => 'integer', 'require_geofence' => 'boolean', 'require_selfie' => 'boolean', 'offline_allowed' => 'boolean', 'min_coverage' => 'integer', 'lock_version' => 'integer'];

    protected static function newFactory(): TimePolicyFactory
    {
        return TimePolicyFactory::new();
    }
}
