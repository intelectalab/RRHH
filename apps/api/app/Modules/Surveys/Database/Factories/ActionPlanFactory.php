<?php

namespace App\Modules\Surveys\Database\Factories;

use App\Modules\Surveys\Infrastructure\Models\ActionPlan;
use App\Modules\Surveys\Infrastructure\Models\Survey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ActionPlan>
 */
class ActionPlanFactory extends Factory
{
    protected $model = ActionPlan::class;

    public function definition(): array
    {
        return [
            'survey_id' => fn (): string => (string) Survey::factory()->createOne(['status' => 'closed'])->getKey(),
            'title' => 'Plan '.Str::random(6),
            'dimension' => 'leadership',
            'status' => 'draft',
        ];
    }
}
