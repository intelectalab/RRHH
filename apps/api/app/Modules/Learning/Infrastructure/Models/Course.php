<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Modules\Learning\Database\Factories\CourseFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla courses. Curso interno o externo (LMS-1): lecciones, evaluación, vigencia y competencia que acredita.
 *
 * @property string $id
 * @property string $tenant_id
 */
class Course extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CourseFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'courses';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): CourseFactory
    {
        return CourseFactory::new();
    }
}
