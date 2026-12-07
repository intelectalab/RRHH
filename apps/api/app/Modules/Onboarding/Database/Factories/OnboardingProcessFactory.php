<?php

namespace App\Modules\Onboarding\Database\Factories;

use App\Modules\Onboarding\Infrastructure\Models\OnboardingProcess;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OnboardingProcess>
 */
class OnboardingProcessFactory extends Factory
{
    protected $model = OnboardingProcess::class;

    public function definition(): array
    {
        return [
            'kind' => 'onboarding',
            'reference_date' => '2026-12-15',
            'status' => 'in_progress',
            'progress_pct' => 0,
        ];
    }
}
