<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\GoalCycle;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Ciclo de objetivos 2026 abierto.
 *
 * @extends Factory<GoalCycle>
 */
class GoalCycleFactory extends Factory
{
    protected $model = GoalCycle::class;

    public function definition(): array
    {
        return [
            'name' => 'Ciclo '.Str::random(6),
            'starts_on' => '2026-01-01',
            'ends_on' => '2026-12-31',
            'status' => 'active',
        ];
    }
}
