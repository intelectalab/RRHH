<?php

namespace App\Modules\Helpdesk\Infrastructure\Models;

use App\Modules\Helpdesk\Database\Factories\TicketFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * ESS-5 · Solicitud del colaborador a RRHH (tickets, ME-31).
 *
 * @property string $id
 * @property string $number
 * @property string $ticket_category_id
 * @property string $requester_user_id
 * @property string|null $employment_id
 * @property string $subject
 * @property string|null $description
 * @property string $status
 * @property string $priority
 * @property string|null $assignee_user_id
 * @property Carbon|null $first_response_due_at
 * @property Carbon|null $resolution_due_at
 * @property Carbon|null $first_responded_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $closed_at
 * @property string $channel
 * @property string|null $sla_policy_id
 * @property string|null $ticket_queue_id
 * @property array<string, mixed>|null $form_data
 * @property Carbon|null $sla_paused_at
 * @property int $sla_paused_minutes
 * @property bool $first_response_breached
 * @property bool $resolution_breached
 * @property Carbon|null $sla_warned_at
 * @property Carbon|null $escalated_at
 * @property int|null $satisfaction_rating
 * @property string|null $satisfaction_comment
 * @property Carbon|null $satisfaction_rated_at
 * @property Carbon|null $satisfaction_requested_at
 * @property string|null $parent_ticket_id
 * @property int $lock_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Ticket extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TicketFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'tickets';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['status' => 'new', 'priority' => 'normal', 'channel' => 'portal', 'sla_paused_minutes' => 0, 'first_response_breached' => false, 'resolution_breached' => false];

    protected $casts = [
        'first_response_due_at' => 'datetime', 'resolution_due_at' => 'datetime', 'first_responded_at' => 'datetime',
        'resolved_at' => 'datetime', 'closed_at' => 'datetime', 'lock_version' => 'integer',
        'form_data' => 'array', 'sla_paused_at' => 'datetime', 'sla_paused_minutes' => 'integer',
        'first_response_breached' => 'boolean', 'resolution_breached' => 'boolean', 'sla_warned_at' => 'datetime',
        'escalated_at' => 'datetime', 'satisfaction_rating' => 'integer', 'satisfaction_rated_at' => 'datetime',
        'satisfaction_requested_at' => 'datetime',
    ];

    protected static function newFactory(): TicketFactory
    {
        return TicketFactory::new();
    }
}
