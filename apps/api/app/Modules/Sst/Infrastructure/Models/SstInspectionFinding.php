<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstInspectionFindingFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * SST-3 · Hallazgo de una inspección (tabla sst_inspection_findings). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstInspectionFinding extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstInspectionFindingFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'sst_inspection_findings';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstInspectionFindingFactory
    {
        return SstInspectionFindingFactory::new();
    }
}
