<?php

namespace App\Modules\Helpdesk\Infrastructure\Models;

use App\Modules\Helpdesk\Database\Factories\SlaPolicyFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * HSD-3 · Política de SLA con plazos por prioridad (sla_policies).
 *
 * @property string $id
 * @property string $name
 * @property int|null $first_response_hours
 * @property int|null $resolution_hours
 * @property bool $business_hours_only
 * @property int $warn_before_pct
 * @property string $status
 */
class SlaPolicy extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SlaPolicyFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'sla_policies';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['business_hours_only' => true, 'warn_before_pct' => 80, 'status' => 'active'];

    protected $casts = ['business_hours_only' => 'boolean', 'first_response_hours' => 'integer', 'resolution_hours' => 'integer', 'warn_before_pct' => 'integer', 'escalation' => 'array'];

    protected static function newFactory(): SlaPolicyFactory
    {
        return SlaPolicyFactory::new();
    }
}
