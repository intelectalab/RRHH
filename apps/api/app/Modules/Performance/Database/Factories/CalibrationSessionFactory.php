<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\CalibrationSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CalibrationSession>
 */
class CalibrationSessionFactory extends Factory
{
    protected $model = CalibrationSession::class;

    public function definition(): array
    {
        return ['performance_cycle_id' => ReviewCycleFactory::new(), 'name' => 'Calibración '.Str::random(5), 'status' => 'in_progress'];
    }
}
