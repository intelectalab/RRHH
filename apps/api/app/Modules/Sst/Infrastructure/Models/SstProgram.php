<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstProgramFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SST-6 · Plan anual de SST (tabla sst_programs). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstProgram extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstProgramFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'sst_programs';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstProgramFactory
    {
        return SstProgramFactory::new();
    }
}
