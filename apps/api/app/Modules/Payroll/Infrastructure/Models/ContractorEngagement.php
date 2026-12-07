<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\ContractorEngagementFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * LOC-1 · Contrato de servicios del locador. Las transiciones van por App\Modules\Payroll\Application\Contractors\Contractors.
 */
class ContractorEngagement extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ContractorEngagementFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'contractor_engagements';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ContractorEngagementFactory
    {
        return ContractorEngagementFactory::new();
    }
}
