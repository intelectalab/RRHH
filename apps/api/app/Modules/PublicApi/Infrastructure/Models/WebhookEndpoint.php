<?php

namespace App\Modules\PublicApi\Infrastructure\Models;

use App\Modules\PublicApi\Database\Factories\WebhookEndpointFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * API-4 · Suscripción de webhook: dirección, eventos y secreto de firma cifrado. Los casos de uso van por consultas; el modelo existe para las fábricas y el arnés de aislamiento.
 *
 * @property string $id
 * @property string $tenant_id
 */
class WebhookEndpoint extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<WebhookEndpointFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'webhook_endpoints';

    protected $guarded = ['id', 'tenant_id'];

    protected static function newFactory(): WebhookEndpointFactory
    {
        return WebhookEndpointFactory::new();
    }
}
