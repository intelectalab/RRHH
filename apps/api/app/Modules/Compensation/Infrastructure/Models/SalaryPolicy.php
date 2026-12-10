<?php

namespace App\Modules\Compensation\Infrastructure\Models;

use App\Modules\Compensation\Database\Factories\SalaryPolicyFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Política salarial versionada de una razón social (COM-7).
 */
class SalaryPolicy extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SalaryPolicyFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'salary_policies';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SalaryPolicyFactory
    {
        return SalaryPolicyFactory::new();
    }
}
