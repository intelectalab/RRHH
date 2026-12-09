<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla course_assessments. Evaluación de un curso (LMS-3).
 *
 * @property string $id
 * @property string $tenant_id
 */
class CourseAssessment extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'course_assessments';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];
}
