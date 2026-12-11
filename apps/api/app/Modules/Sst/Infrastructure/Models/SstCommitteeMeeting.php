<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstCommitteeMeetingFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * SST-11 · Sesión del comité de SST (tabla sst_committee_meetings). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstCommitteeMeeting extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstCommitteeMeetingFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'sst_committee_meetings';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstCommitteeMeetingFactory
    {
        return SstCommitteeMeetingFactory::new();
    }
}
