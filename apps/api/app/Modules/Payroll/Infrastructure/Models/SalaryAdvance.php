<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\SalaryAdvanceFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRE-2 · Adelanto (ME-22). Las transiciones van por App\Modules\Payroll\Application\Loans\SalaryAdvances.
 */
class SalaryAdvance extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SalaryAdvanceFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'salary_advances';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SalaryAdvanceFactory
    {
        return SalaryAdvanceFactory::new();
    }
}
