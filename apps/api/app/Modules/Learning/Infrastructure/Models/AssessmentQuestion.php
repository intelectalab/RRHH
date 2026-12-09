<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla assessment_questions. Pregunta del banco de una evaluación (LMS-3).
 *
 * @property string $id
 * @property string $tenant_id
 */
class AssessmentQuestion extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'assessment_questions';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];
}
