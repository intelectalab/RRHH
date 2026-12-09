<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\Review;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Review>
 */
class ReviewFactory extends Factory
{
    protected $model = Review::class;

    public function definition(): array
    {
        return ['performance_cycle_participant_id' => ReviewCycleParticipantFactory::new(), 'relationship' => 'self', 'status' => 'pending'];
    }
}
