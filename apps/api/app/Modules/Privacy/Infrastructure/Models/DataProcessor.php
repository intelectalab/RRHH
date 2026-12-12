<?php

namespace App\Modules\Privacy\Infrastructure\Models;

use App\Modules\Privacy\Database\Factories\DataProcessorFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * PRI-3 · Encargado de tratamiento o transferencia. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class DataProcessor extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<DataProcessorFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'data_processors';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): DataProcessorFactory
    {
        return DataProcessorFactory::new();
    }
}
