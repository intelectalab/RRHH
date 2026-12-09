<?php

namespace App\Modules\Learning\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla lesson_progress. Avance por lección (LMS-2).
 *
 * @property string $id
 * @property string $tenant_id
 */
class LessonProgress extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'lesson_progress';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];
}
