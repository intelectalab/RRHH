<?php

namespace App\Modules\Scheduling\Infrastructure\Models;

use App\Modules\Scheduling\Database\Factories\ShiftSwapRequestFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Tabla shift_swap_requests · TUR-6 · Intercambio de turno entre compañeros: el compañero acepta y el jefe aprueba por el flujo (WFL-2).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $requester_employment_id
 * @property string $counterpart_employment_id
 * @property string $requester_assignment_id
 * @property string|null $counterpart_assignment_id
 * @property string $status
 * @property string|null $workflow_instance_id
 * @property string|null $requested_by_user_id
 * @property string|null $reason
 * @property Carbon|null $accepted_at
 * @property Carbon|null $decided_at
 * @property string|null $decision_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ShiftSwapRequest extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ShiftSwapRequestFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'shift_swap_requests';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $attributes = ['status' => 'pending'];

    protected $casts = ['accepted_at' => 'datetime', 'decided_at' => 'datetime', 'lock_version' => 'integer'];

    protected static function newFactory(): ShiftSwapRequestFactory
    {
        return ShiftSwapRequestFactory::new();
    }
}
