<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\CoreHR\Database\Factories\EmploymentFactory;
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
            'manager_employment_id' => fn (): string => (string) EmploymentFactory::new()->createOne()->getKey(),
            'report_employment_id' => fn (): string => (string) EmploymentFactory::new()->createOne()->getKey(),
            'cadence' => 'biweekly',
            'is_active' => true,
        ];
    }
}
