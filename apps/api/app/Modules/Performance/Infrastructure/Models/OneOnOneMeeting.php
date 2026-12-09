<?php

namespace App\Modules\Performance\Infrastructure\Models;

use App\Modules\Performance\Database\Factories\OneOnOneMeetingFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla one_on_one_meetings: reunión 1:1 de una serie (FBK-1).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $one_on_one_series_id
 * @property Carbon $scheduled_at
 * @property Carbon|null $held_at
 * @property string $status
 * @property string|null $shared_notes
 * @property string|null $held_by_user_id
 * @property string|null $cancellation_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int $lock_version
 */
class OneOnOneMeeting extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OneOnOneMeetingFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'one_on_one_meetings';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['scheduled_at' => 'datetime', 'held_at' => 'datetime'];

    protected static function newFactory(): OneOnOneMeetingFactory
    {
        return OneOnOneMeetingFactory::new();
    }
}
