<?php

namespace App\Modules\Grievances\Infrastructure\Models;

use App\Modules\Grievances\Database\Factories\HarassmentCommitteeFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla harassment_committees. Comité de intervención frente al hostigamiento sexual o delegado (DEN-7).
 *
 * @property string $id
 * @property string $tenant_id
 */
class HarassmentCommittee extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<HarassmentCommitteeFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'harassment_committees';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): HarassmentCommitteeFactory
    {
        return HarassmentCommitteeFactory::new();
    }
}
