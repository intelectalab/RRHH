<?php

namespace App\Modules\Integrations\Database\Factories;

use App\Modules\Integrations\Infrastructure\Models\Integration;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Integración de reloj ZKTeco en borrador de la organización actual, con el conector falso.
 *
 * @extends Factory<Integration>
 */
class IntegrationFactory extends Factory
{
    protected $model = Integration::class;

    public function definition(): array
    {
        return ['connector_code' => 'zkteco', 'name' => 'Reloj '.Str::random(5), 'status' => 'draft', 'use_fake_adapter' => true, 'config' => ['host' => '10.0.0.10']];
    }
}
