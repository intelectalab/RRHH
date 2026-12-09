<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla course_lessons. Lección de un curso (LMS-1, LMS-2).
 *
 * @property string $id
 * @property string $tenant_id
 */
class CourseLesson extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use SoftDeletes;

    protected $table = 'course_lessons';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];
}
