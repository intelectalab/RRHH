<?php

namespace App\Modules\Careers\Database\Factories;

use App\Modules\Careers\Infrastructure\Models\SuccessionPlan;
use App\Modules\Organization\Database\Factories\PositionFactory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * CAR-4 · Plan de sucesión de una posición crítica (tabla succession_plans).
 *
 * @extends Factory<SuccessionPlan>
 */
class SuccessionPlanFactory extends Factory
{
    protected $model = SuccessionPlan::class;

    public function definition(): array
    {
        return [
            'position_id' => fn (): string => (string) PositionFactory::new()->createOne()->getKey(),
            'criticality' => 'high',
            'status' => 'active',
        ];
    }
}
