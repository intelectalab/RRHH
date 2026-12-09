<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Modules\Learning\Database\Factories\CourseCategoryFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla course_categories. Categoría de cursos (LMS-1).
 *
 * @property string $id
 * @property string $tenant_id
 */
class CourseCategory extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CourseCategoryFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'course_categories';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): CourseCategoryFactory
    {
        return CourseCategoryFactory::new();
    }
}
