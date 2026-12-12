<?php

namespace App\Modules\Reports\Infrastructure\Models;

use App\Modules\Reports\Database\Factories\ReportFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * RPT-2 · Reporte guardado (tabla report_definitions), para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Report extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ReportFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'report_definitions';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ReportFactory
    {
        return ReportFactory::new();
    }
}
