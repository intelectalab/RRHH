<?php

namespace App\Modules\Compliance\Infrastructure\Models;

use App\Modules\Compliance\Database\Factories\InspectionFileFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * CUM-6 · Expediente de inspección (tabla inspection_dossiers). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class InspectionFile extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<InspectionFileFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'inspection_dossiers';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): InspectionFileFactory
    {
        return InspectionFileFactory::new();
    }
}
