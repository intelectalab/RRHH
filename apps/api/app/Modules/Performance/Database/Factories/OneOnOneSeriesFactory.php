<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\CoreHR\Infrastructure\Models\Employment;
use App\Modules\Performance\Infrastructure\Models\OneOnOneSeries;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OneOnOneSeries>
 */
class OneOnOneSeriesFactory extends Factory
{
    protected $model = OneOnOneSeries::class;

    public function definition(): array
    {
        return [
            'manager_employment_id' => fn (): string => (string) Employment::factory()->create()->getKey(),
            'report_employment_id' => fn (): string => (string) Employment::factory()->create()->getKey(),
            'cadence' => 'biweekly',
            'is_active' => true,
        ];
    }
}
