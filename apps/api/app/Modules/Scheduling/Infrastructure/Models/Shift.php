<?php

namespace App\Modules\Scheduling\Infrastructure\Models;

use App\Modules\Scheduling\Database\Factories\ShiftFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Tabla shifts · TUR-3 · Turno del catálogo, agrupado por sede; un turno partido tiene dos tramos.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $code
 * @property string $name
 * @property string $kind
 * @property string $start_time
 * @property string $end_time
 * @property bool $crosses_midnight
 * @property int $break_minutes
 * @property string|null $color
 * @property string|null $second_start_time
 * @property string|null $second_end_time
 * @property string|null $site_id
 * @property bool $generates_night_hours
 * @property string $status
 * @property Carbon|null $archived_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Shift extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ShiftFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'shifts';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $attributes = ['status' => 'active'];

    protected $casts = ['crosses_midnight' => 'boolean', 'break_minutes' => 'integer', 'generates_night_hours' => 'boolean', 'archived_at' => 'datetime', 'lock_version' => 'integer'];

    protected static function newFactory(): ShiftFactory
    {
        return ShiftFactory::new();
    }
}
