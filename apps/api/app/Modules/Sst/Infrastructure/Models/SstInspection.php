<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstInspectionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SST-3 · Inspección de SST (tabla sst_inspections). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstInspection extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstInspectionFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'sst_inspections';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstInspectionFactory
    {
        return SstInspectionFactory::new();
    }
}
