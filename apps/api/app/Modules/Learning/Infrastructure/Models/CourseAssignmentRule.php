<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Modules\Learning\Database\Factories\CourseAssignmentRuleFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla course_assignment_rules. Regla de asignación de un curso (LMS-5, RN-LMS-04).
 *
 * @property string $id
 * @property string $tenant_id
 */
class CourseAssignmentRule extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CourseAssignmentRuleFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'course_assignment_rules';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): CourseAssignmentRuleFactory
    {
        return CourseAssignmentRuleFactory::new();
    }
}
