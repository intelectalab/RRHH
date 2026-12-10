<?php

namespace App\Modules\HelpCenter\Infrastructure\Models;

use App\Modules\HelpCenter\Database\Factories\KbCategoryFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * HSD-5 · Categoría de la base de conocimiento de la organización (kb_categories): agrupa artículos y preguntas
 * frecuentes del centro de ayuda y de la mesa de ayuda.
 *
 * @property string $id
 * @property string $name
 * @property string|null $parent_id
 * @property int $sort_order
 * @property string|null $description
 * @property string $status
 */
class KbCategory extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<KbCategoryFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'kb_categories';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['status' => 'active', 'sort_order' => 0];

    protected $casts = ['sort_order' => 'integer'];

    protected static function newFactory(): KbCategoryFactory
    {
        return KbCategoryFactory::new();
    }
}
