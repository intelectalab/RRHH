<?php

namespace App\Modules\Payroll\Infrastructure\Models;

use App\Modules\Payroll\Database\Factories\LoanFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRE-1 · Préstamo (ME-21). Las transiciones van por App\Modules\Payroll\Application\Loans\Loans.
 */
class Loan extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<LoanFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'loans';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): LoanFactory
    {
        return LoanFactory::new();
    }
}
