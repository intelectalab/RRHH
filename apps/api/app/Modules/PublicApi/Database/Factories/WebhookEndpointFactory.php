<?php

namespace App\Modules\PublicApi\Database\Factories;

use App\Modules\PublicApi\Infrastructure\Models\WebhookEndpoint;
use App\Shared\Security\FieldCipher;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * API-4 · Suscripción de webhook activa a la alta de colaboradores.
 *
 * @extends Factory<WebhookEndpoint>
 */
class WebhookEndpointFactory extends Factory
{
    protected $model = WebhookEndpoint::class;

    public function definition(): array
    {
        return ['name' => 'Receptor '.Str::random(5), 'url' => 'https://receptor.example.test/hooks/'.Str::lower(Str::random(6)),
            'secret_enc' => FieldCipher::encrypt('whsec_'.Str::random(32)), 'event_types' => '{employee.created}', 'status' => 'active', 'api_version' => 'v1'];
    }
}
