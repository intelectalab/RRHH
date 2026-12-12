<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\DataProcessor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * PRI-3 · Encargado de tratamiento o transferencia.
 *
 * @extends Factory<DataProcessor>
 */
class DataProcessorFactory extends Factory
{
    protected $model = DataProcessor::class;

    public function definition(): array
    {
        return ['name' => 'Encargado '.Str::random(6), 'kind' => 'processor', 'status' => 'active'];
    }
}
