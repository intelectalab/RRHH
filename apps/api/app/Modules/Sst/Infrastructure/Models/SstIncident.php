<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstIncidentFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SST-1 · Incidente, accidente o enfermedad ocupacional (tabla sst_incidents). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstIncident extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstIncidentFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'sst_incidents';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstIncidentFactory
    {
        return SstIncidentFactory::new();
    }
}
