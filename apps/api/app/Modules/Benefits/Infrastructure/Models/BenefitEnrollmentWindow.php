<?php

namespace App\Modules\Benefits\Infrastructure\Models;

use App\Modules\Benefits\Database\Factories\BenefitEnrollmentWindowFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * BNF-3 · RN-BNF-03 · Ventana de inscripción (tabla benefit_enrollment_windows), para las fábricas y el arnés.
 *
 * @property string $id
 * @property string $tenant_id
 */
class BenefitEnrollmentWindow extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<BenefitEnrollmentWindowFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'benefit_enrollment_windows';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): BenefitEnrollmentWindowFactory
    {
        return BenefitEnrollmentWindowFactory::new();
    }
}
