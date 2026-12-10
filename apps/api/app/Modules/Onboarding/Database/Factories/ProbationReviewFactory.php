<?php

namespace App\Modules\Onboarding\Database\Factories;

use App\Modules\CoreHR\Database\Factories\EmploymentFactory;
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
            'employment_id' => fn (): string => (string) EmploymentFactory::new()->createOne()->getKey(),
            'probation_ends_on' => '2027-03-15',
            'status' => 'pending',
        ];
    }
}
