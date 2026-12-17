<?php

namespace App\Modules\PublicApi\Database\Factories;

use App\Modules\PublicApi\Infrastructure\Models\WebhookDelivery;
use App\Modules\PublicApi\Infrastructure\Models\WebhookEndpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * API-4 · Entrega fallida de un evento de prueba (sirve para reintentar).
 *
 * @extends Factory<WebhookDelivery>
 */
class WebhookDeliveryFactory extends Factory
{
    protected $model = WebhookDelivery::class;

    public function definition(): array
    {
        $id = (string) Str::uuid();

        return ['webhook_endpoint_id' => WebhookEndpoint::factory(), 'event_type' => 'employee.created', 'status' => 'failed', 'attempt' => 1,
            'payload' => json_encode(['id' => $id, 'type' => 'employee.created', 'api_version' => 'v1', 'data' => ['employee_id' => (string) Str::uuid()]])];
    }
}
