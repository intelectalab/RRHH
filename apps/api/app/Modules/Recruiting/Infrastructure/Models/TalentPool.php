<?php

namespace App\Modules\Recruiting\Infrastructure\Models;

use App\Modules\Recruiting\Database\Factories\TalentPoolFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla talent_pools (ATS-7). Grupos de la base de talento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class TalentPool extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TalentPoolFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'talent_pools';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): TalentPoolFactory
    {
        return TalentPoolFactory::new();
    }
}
