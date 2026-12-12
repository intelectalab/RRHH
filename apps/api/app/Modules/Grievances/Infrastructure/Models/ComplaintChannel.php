<?php

namespace App\Modules\Grievances\Infrastructure\Models;

use App\Modules\Grievances\Database\Factories\ComplaintChannelFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla complaint_channels. Canal de denuncias con su enlace público y receptores (DEN-1).
 *
 * @property string $id
 * @property string $tenant_id
 */
class ComplaintChannel extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ComplaintChannelFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'complaint_channels';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): ComplaintChannelFactory
    {
        return ComplaintChannelFactory::new();
    }
}
