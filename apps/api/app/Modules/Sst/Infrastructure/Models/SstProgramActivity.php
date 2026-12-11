<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstProgramActivityFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * SST-6 · Actividad del plan anual (tabla sst_program_activities). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstProgramActivity extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstProgramActivityFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'sst_program_activities';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstProgramActivityFactory
    {
        return SstProgramActivityFactory::new();
    }
}
