<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstElectionFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * SST-10 · Proceso electoral del comité de SST (tabla sst_committee_elections). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstElection extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstElectionFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'sst_committee_elections';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstElectionFactory
    {
        return SstElectionFactory::new();
    }
}
