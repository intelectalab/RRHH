<?php

namespace App\Modules\Alerts\Infrastructure\Models;

use App\Modules\Alerts\Database\Factories\AlertRuleFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * ALE-1 · Regla de alerta de la organización. Los casos de uso escriben por AlertRules; el modelo existe para las
 * pruebas de aislamiento y las fábricas.
 *
 * @property string $id
 * @property string $code
 */
class AlertRule extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AlertRuleFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'alert_rules';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): AlertRuleFactory
    {
        return AlertRuleFactory::new();
    }
}
