<?php

namespace App\Modules\Communications\Infrastructure\Models;

use App\Modules\Communications\Database\Factories\CompanyEventFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * CIN-4 · Evento de RRHH con inscripción (tabla calendar_events).
 * El acceso de los casos de uso va por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class CompanyEvent extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CompanyEventFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'calendar_events';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): CompanyEventFactory
    {
        return CompanyEventFactory::new();
    }
}
