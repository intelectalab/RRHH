<?php

namespace App\Modules\Helpdesk\Infrastructure\Models;

use App\Modules\Helpdesk\Database\Factories\TicketResponseTemplateFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * HSD-4 · Respuesta predefinida de la mesa de ayuda (ticket_response_templates).
 *
 * @property string $id
 * @property string $name
 * @property string $body
 * @property string|null $ticket_queue_id
 * @property string|null $kb_article_id
 * @property string $status
 */
class TicketResponseTemplate extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TicketResponseTemplateFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'ticket_response_templates';

    protected $guarded = ['id', 'tenant_id'];

    protected $attributes = ['status' => 'active'];

    protected $casts = [];

    protected static function newFactory(): TicketResponseTemplateFactory
    {
        return TicketResponseTemplateFactory::new();
    }
}
