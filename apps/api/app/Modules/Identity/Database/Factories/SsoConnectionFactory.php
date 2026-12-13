<?php

namespace App\Modules\Identity\Database\Factories;

use App\Modules\Identity\Infrastructure\Models\SsoConnection;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Conexión OIDC en borrador de la organización actual.
 *
 * @extends Factory<SsoConnection>
 */
class SsoConnectionFactory extends Factory
{
    protected $model = SsoConnection::class;

    public function definition(): array
    {
        return ['name' => 'Proveedor '.Str::random(5), 'protocol' => 'oidc', 'issuer' => 'https://idp.example.test', 'client_id' => 'gestiahr', 'status' => 'draft'];
    }
}
