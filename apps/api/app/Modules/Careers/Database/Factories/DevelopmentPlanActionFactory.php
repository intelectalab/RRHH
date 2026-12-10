<?php

namespace App\Modules\Careers\Database\Factories;

use App\Modules\Careers\Infrastructure\Models\DevelopmentPlanAction;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CAR-1 · Acción de un plan de desarrollo (tabla development_plan_actions).
 *
 * @extends Factory<DevelopmentPlanAction>
 */
class DevelopmentPlanActionFactory extends Factory
{
    protected $model = DevelopmentPlanAction::class;

    public function definition(): array
    {
        return [
            'development_plan_id' => fn (): string => (string) DevelopmentPlanFactory::new()->createOne(['status' => 'active'])->getKey(),
            'action_kind' => 'project',
            'description' => 'Acción '.Str::random(6),
            'status' => 'pending',
        ];
    }
}
