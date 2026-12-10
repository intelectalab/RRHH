<?php

namespace App\Modules\Benefits\Infrastructure\Models;

use App\Modules\Benefits\Database\Factories\BenefitEnrollmentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * BNF-3 · Inscripción de un colaborador a un beneficio (tabla benefit_enrollments). Los casos de uso van por
 * consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 */
class BenefitEnrollment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<BenefitEnrollmentFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'benefit_enrollments';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): BenefitEnrollmentFactory
    {
        return BenefitEnrollmentFactory::new();
    }
}
