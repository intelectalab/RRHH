<?php

namespace App\Modules\Helpdesk\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * HSD-4 · Agente de una cola (ticket_queue_members).
 *
 * @property string $id
 * @property string $ticket_queue_id
 * @property string $user_id
 * @property bool $is_active
 */
class TicketQueueMember extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'ticket_queue_members';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['is_active' => true];

    protected $casts = ['is_active' => 'boolean'];
}
