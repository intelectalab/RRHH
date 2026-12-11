<?php

namespace App\Modules\Sst\Infrastructure\Models;

use App\Modules\Sst\Database\Factories\SstCommitteeMemberFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * SST-7 · Miembro del comité de SST (tabla sst_committee_members). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SstCommitteeMember extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SstCommitteeMemberFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'sst_committee_members';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SstCommitteeMemberFactory
    {
        return SstCommitteeMemberFactory::new();
    }
}
