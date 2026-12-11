<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstChecklistTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SST-3 · Plantilla de lista de verificación (tabla sst_checklist_templates). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstChecklistTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstChecklistTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'sst_checklist_templates';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstChecklistTemplateFactory
    {
        return SstChecklistTemplateFactory::new();
    }
}
