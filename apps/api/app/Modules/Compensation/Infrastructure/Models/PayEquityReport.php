<?php

namespace App\Modules\Compensation\Infrastructure\Models;

use App\Modules\Compensation\Database\Factories\PayEquityReportFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Reporte de brecha salarial a una fecha de corte (COM-8).
 */
class PayEquityReport extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PayEquityReportFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'pay_equity_reports';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): PayEquityReportFactory
    {
        return PayEquityReportFactory::new();
    }
}
