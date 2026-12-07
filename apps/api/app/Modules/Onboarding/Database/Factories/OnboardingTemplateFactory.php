<?php

namespace App\Modules\Onboarding\Database\Factories;

use App\Modules\Onboarding\Infrastructure\Models\OnboardingTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<OnboardingTemplate>
 */
class OnboardingTemplateFactory extends Factory
{
    protected $model = OnboardingTemplate::class;

    public function definition(): array
    {
        return [
            'name' => 'Plantilla '.Str::random(6),
            'kind' => 'onboarding',
            'status' => 'draft',
            'version' => 1,
        ];
    }
}
