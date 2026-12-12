<?php

namespace App\Modules\Reports\Infrastructure\Models;

use App\Modules\Reports\Database\Factories\ReportRunFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * RPT-2 · Ejecución de un reporte (tabla report_runs, solo anexado), para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ReportRun extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ReportRunFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'report_runs';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ReportRunFactory
    {
        return ReportRunFactory::new();
    }
}
