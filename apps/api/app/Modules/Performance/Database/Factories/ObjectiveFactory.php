<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\Objective;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Objetivo corporativo en borrador de un ciclo nuevo.
 *
 * @extends Factory<Objective>
 */
class ObjectiveFactory extends Factory
{
    protected $model = Objective::class;

    public function definition(): array
    {
        return [
            'goal_cycle_id' => fn (): string => (string) GoalCycleFactory::new()->createOne()->getKey(),
            'level' => 'company',
            'title' => 'Objetivo '.Str::random(8),
            'status' => 'draft',
            'visibility' => 'public',
            'progress_pct' => '0',
        ];
    }
}
