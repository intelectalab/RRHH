<?php

namespace App\Modules\Careers\Infrastructure\Models;

use App\Modules\Careers\Database\Factories\PotentialQuestionnaireFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CAR-6 · Cuestionario de potencial de la matriz 9-box (tabla potential_questionnaires).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class PotentialQuestionnaire extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<PotentialQuestionnaireFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'potential_questionnaires';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): PotentialQuestionnaireFactory
    {
        return PotentialQuestionnaireFactory::new();
    }
}
