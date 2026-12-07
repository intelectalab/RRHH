<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\ContractorWithholdingSuspensionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * LOC-3 · Constancia de suspensión de retenciones de cuarta categoría (con vigencia).
 */
class ContractorWithholdingSuspension extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ContractorWithholdingSuspensionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'contractor_withholding_suspensions';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ContractorWithholdingSuspensionFactory
    {
        return ContractorWithholdingSuspensionFactory::new();
    }
}
