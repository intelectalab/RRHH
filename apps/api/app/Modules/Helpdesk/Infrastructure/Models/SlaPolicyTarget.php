<?php

namespace App\Modules\Helpdesk\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * HSD-3 · Plazos de una política de SLA para una prioridad (sla_policy_targets).
 *
 * @property string $id
 * @property string $sla_policy_id
 * @property string $priority
 * @property int $first_response_hours
 * @property int $resolution_hours
 */
class SlaPolicyTarget extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'sla_policy_targets';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['priority' => 'normal'];

    protected $casts = ['first_response_hours' => 'integer', 'resolution_hours' => 'integer'];
}
