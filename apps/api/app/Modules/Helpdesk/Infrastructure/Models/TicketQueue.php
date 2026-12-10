<?php

namespace App\Modules\Helpdesk\Infrastructure\Models;

use App\Modules\Helpdesk\Database\Factories\TicketQueueFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * HSD-4 · Cola de atención de la mesa de ayuda (ticket_queues).
 *
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property string $assignment_mode
 * @property string|null $supervisor_user_id
 * @property bool $is_confidential
 * @property string|null $last_assigned_user_id
 * @property string $status
 * @property int $lock_version
 */
class TicketQueue extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TicketQueueFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'ticket_queues';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['assignment_mode' => 'manual', 'is_confidential' => false, 'status' => 'active'];

    protected $casts = ['is_confidential' => 'boolean', 'lock_version' => 'integer'];

    protected static function newFactory(): TicketQueueFactory
    {
        return TicketQueueFactory::new();
    }
}
