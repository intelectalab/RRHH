<?php

namespace App\Modules\Onboarding\Database\Factories;

use App\Modules\CoreHR\Infrastructure\Models\Employment;
use App\Modules\Onboarding\Infrastructure\Models\ProbationReview;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProbationReview>
 */
class ProbationReviewFactory extends Factory
{
    protected $model = ProbationReview::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => (string) Employment::factory()->create()->getKey(),
            'probation_ends_on' => '2027-03-15',
            'status' => 'pending',
        ];
    }
}
