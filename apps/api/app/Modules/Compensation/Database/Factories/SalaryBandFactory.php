<?php

namespace App\Modules\Compensation\Database\Factories;

use App\Modules\Compensation\Infrastructure\Models\SalaryBand;
use App\Modules\Organization\Database\Factories\JobLevelFactory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SalaryBand>
 */
class SalaryBandFactory extends Factory
{
    protected $model = SalaryBand::class;

    public function definition(): array
    {
        return [
            'name' => 'Banda '.Str::random(5),
            'band_key' => (string) Str::uuid(),
            'job_level_id' => fn (): string => JobLevelFactory::new()->createOne()->getKey(),
            'min_amount' => '2000.00',
            'mid_amount' => '2500.00',
            'max_amount' => '3000.00',
            'currency' => 'PEN',
            'valid_from' => '2026-01-01',
        ];
    }
}
