<?php

namespace App\Modules\Alerts\Infrastructure\Models;

use App\Modules\Alerts\Database\Factories\AlertFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * ALE-1 · Alerta explicada. La escribe el motor (AlertEngine) y la gestiona la bandeja (AlertInbox); el modelo existe
 * para las pruebas de aislamiento y las fábricas.
 *
 * @property string $id
 * @property string $status
 */
class Alert extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AlertFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'alerts';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AlertFactory
    {
        return AlertFactory::new();
    }
}
