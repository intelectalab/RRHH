<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\CalibrationSessionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla calibration_sessions. Sesión de calibración (DES-5).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $status
 */
class CalibrationSession extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CalibrationSessionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'calibration_sessions';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CalibrationSessionFactory
    {
        return CalibrationSessionFactory::new();
    }
}
