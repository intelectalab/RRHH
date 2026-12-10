<?php

namespace App\Modules\Communications\Infrastructure\Models;

use App\Modules\Communications\Database\Factories\CelebrationTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CIN-4 · Plantilla de las publicaciones automáticas de cumpleaños y aniversarios (tabla celebration_templates).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class CelebrationTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CelebrationTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'celebration_templates';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CelebrationTemplateFactory
    {
        return CelebrationTemplateFactory::new();
    }
}
