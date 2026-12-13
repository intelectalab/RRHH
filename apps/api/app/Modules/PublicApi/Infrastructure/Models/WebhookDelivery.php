<?php

namespace App\Modules\PublicApi\Infrastructure\Models;

use App\Modules\PublicApi\Database\Factories\WebhookDeliveryFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * API-4 · Entrega de un evento a una suscripción, con sus intentos y la última respuesta. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class WebhookDelivery extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<WebhookDeliveryFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'webhook_deliveries';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): WebhookDeliveryFactory
    {
        return WebhookDeliveryFactory::new();
    }
}
