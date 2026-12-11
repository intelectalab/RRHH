<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\RiskMatrixFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SST-2 · Matriz IPERC (tabla risk_matrices). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class RiskMatrix extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<RiskMatrixFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'risk_matrices';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): RiskMatrixFactory
    {
        return RiskMatrixFactory::new();
    }
}
