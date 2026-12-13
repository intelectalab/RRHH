<?php

namespace App\Modules\Integrations\Infrastructure\Models;

use App\Modules\Integrations\Database\Factories\CalendarLinkFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla calendar_links · Calendario corporativo que conecta un usuario (INT-6). El correo de la cuenta va cifrado.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $integration_id
 * @property string|null $account_email_enc
 * @property bool $block_absences
 * @property bool $sync_meetings
 * @property string $status
 * @property mixed $revoked_at
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class CalendarLink extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<CalendarLinkFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'calendar_links';

    protected $hidden = ['account_email_enc'];

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected $casts = ['block_absences' => 'boolean', 'sync_meetings' => 'boolean', 'revoked_at' => 'datetime'];

    protected static function newFactory(): CalendarLinkFactory
    {
        return CalendarLinkFactory::new();
    }
}
