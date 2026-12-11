<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\SstIncident;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-1 · Incidente, accidente o enfermedad ocupacional (tabla sst_incidents).
 *
 * @extends Factory<SstIncident>
 */
class SstIncidentFactory extends Factory
{
    protected $model = SstIncident::class;

    public function definition(): array
    {
        return ['legal_entity_id' => fn (): string => SstFactories::legalEntity(), 'number' => 'SST-'.now()->format('Y').'-'.random_int(10000, 99999), 'kind' => 'incident', 'occurred_at' => now()->subDay(), 'description' => 'Incidente '.Str::random(6), 'status' => 'reported'];
    }
}
