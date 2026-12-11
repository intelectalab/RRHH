<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\RiskMatrix;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * SST-2 · Matriz IPERC (tabla risk_matrices).
 *
 * @extends Factory<RiskMatrix>
 */
class RiskMatrixFactory extends Factory
{
    protected $model = RiskMatrix::class;

    public function definition(): array
    {
        return ['legal_entity_id' => fn (): string => SstFactories::legalEntity(), 'title' => 'IPERC '.Str::random(6), 'version' => 1, 'status' => 'draft'];
    }
}
