<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstCommitteeFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * SST-7 · Comité o supervisor de SST (tabla sst_committees). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstCommittee extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstCommitteeFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'sst_committees';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstCommitteeFactory
    {
        return SstCommitteeFactory::new();
    }
}
