<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\ContractorFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * LOC-1 · Prestador de servicios (locador). Los cambios van por App\Modules\Payroll\Application\Contractors\Contractors.
 */
class Contractor extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ContractorFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'contractors';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ContractorFactory
    {
        return ContractorFactory::new();
    }
}
