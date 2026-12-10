<?php

namespace App\Modules\Compensation\Infrastructure\Models;

use App\Modules\Compensation\Database\Factories\SalaryPolicyCommunicationFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Comunicación de la política salarial y su acuse (COM-7, RN-COM-08).
 */
class SalaryPolicyCommunication extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SalaryPolicyCommunicationFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'salary_policy_communications';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SalaryPolicyCommunicationFactory
    {
        return SalaryPolicyCommunicationFactory::new();
    }
}
