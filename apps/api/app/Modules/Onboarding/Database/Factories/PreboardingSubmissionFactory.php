<?php

namespace App\Modules\Onboarding\Database\Factories;

use App\Modules\Onboarding\Infrastructure\Models\PreboardingSubmission;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PreboardingSubmission>
 */
class PreboardingSubmissionFactory extends Factory
{
    protected $model = PreboardingSubmission::class;

    public function definition(): array
    {
        return [
            'onboarding_process_id' => fn (): string => (string) OnboardingProcessFactory::new()->state(['status' => 'preboarding'])->createOne()->getKey(),
            'access_token_hash' => hash('sha256', Str::random(40)),
            'status' => 'invited',
        ];
    }
}
