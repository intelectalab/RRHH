<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\ImpactAssessmentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRI-5 · Evaluación de impacto versionada. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class ImpactAssessment extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ImpactAssessmentFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'impact_assessments';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ImpactAssessmentFactory
    {
        return ImpactAssessmentFactory::new();
    }
}
