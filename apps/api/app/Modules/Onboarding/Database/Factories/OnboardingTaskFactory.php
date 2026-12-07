<?php

namespace App\Modules\Onboarding\Database\Factories;

use App\Modules\Onboarding\Infrastructure\Models\OnboardingTask;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OnboardingTask>
 */
class OnboardingTaskFactory extends Factory
{
    protected $model = OnboardingTask::class;

    public function definition(): array
    {
        return [
            'onboarding_process_id' => fn (): string => (string) OnboardingProcessFactory::new()->createOne()->getKey(),
            'title' => 'Tarea '.Str::random(6),
            'task_kind' => 'task',
            'status' => 'pending',
        ];
    }
}
