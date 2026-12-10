<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\OneOnOneSeriesFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Tabla one_on_one_series: serie de reuniones 1:1 entre un jefe y un colaborador (FBK-1).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $manager_employment_id
 * @property string $report_employment_id
 * @property string $cadence
 * @property int|null $cadence_days
 * @property bool $is_active
 * @property Carbon|null $closed_at
 * @property string|null $closed_reason
 * @property Carbon|null $reminded_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
class OneOnOneSeries extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OneOnOneSeriesFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'one_on_one_series';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['is_active' => 'boolean', 'cadence_days' => 'integer', 'closed_at' => 'datetime', 'reminded_at' => 'datetime'];

    protected static function newFactory(): OneOnOneSeriesFactory
    {
        return OneOnOneSeriesFactory::new();
    }
}
