<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\CoreHR\Database\Factories\EmploymentFactory;
use App\Modules\Performance\Infrastructure\Models\ReviewCycleParticipant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReviewCycleParticipant>
 */
class ReviewCycleParticipantFactory extends Factory
{
    protected $model = ReviewCycleParticipant::class;

    public function definition(): array
    {
        return ['performance_cycle_id' => ReviewCycleFactory::new(), 'employment_id' => EmploymentFactory::new(), 'status' => 'pending'];
    }
}
