<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstTrainingFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SST-6 · Capacitación de SST (tabla sst_trainings). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstTraining extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstTrainingFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'sst_trainings';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstTrainingFactory
    {
        return SstTrainingFactory::new();
    }
}
