<?php

namespace App\Modules\Compensation\Infrastructure\Models;

use App\Modules\Compensation\Database\Factories\PayEquityReportLineFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Línea del reporte de brecha por categoría (COM-8).
 */
class PayEquityReportLine extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PayEquityReportLineFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'pay_equity_report_lines';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): PayEquityReportLineFactory
    {
        return PayEquityReportLineFactory::new();
    }
}
