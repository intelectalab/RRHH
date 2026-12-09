<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\ReviewTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla review_templates. Formulario de evaluación versionado (DES-2).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $status
 */
class ReviewTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ReviewTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'review_templates';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): ReviewTemplateFactory
    {
        return ReviewTemplateFactory::new();
    }
}
