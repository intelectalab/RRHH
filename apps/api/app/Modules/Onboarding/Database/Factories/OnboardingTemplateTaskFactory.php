<?php

namespace App\Modules\Onboarding\Database\Factories;

use App\Modules\Onboarding\Infrastructure\Models\OnboardingTemplateTask;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OnboardingTemplateTask>
 */
class OnboardingTemplateTaskFactory extends Factory
{
    protected $model = OnboardingTemplateTask::class;

    public function definition(): array
    {
        return [
            'onboarding_template_id' => fn (): string => (string) OnboardingTemplateFactory::new()->createOne()->getKey(),
            'title' => 'Tarea '.Str::random(6),
            'offset_days' => 0,
            'assignee_kind' => 'hr',
            'task_kind' => 'task',
        ];
    }
}
