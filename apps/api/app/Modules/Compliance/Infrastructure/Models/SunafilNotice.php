<?php

namespace App\Modules\Compliance\Infrastructure\Models;

use App\Modules\Compliance\Database\Factories\SunafilNoticeFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * CUM-7 · Notificación de la casilla electrónica (tabla mailbox_notices). Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de
 * aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class SunafilNotice extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<SunafilNoticeFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'mailbox_notices';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): SunafilNoticeFactory
    {
        return SunafilNoticeFactory::new();
    }
}
