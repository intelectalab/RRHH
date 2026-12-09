<?php

namespace App\Modules\Learning\Database\Factories;

use App\Modules\Learning\Infrastructure\Models\TrainingSession;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<TrainingSession>
 */
class TrainingSessionFactory extends Factory
{
    protected $model = TrainingSession::class;

    public function definition(): array
    {
        return [
            'course_id' => fn (): string => (string) CourseFactory::new()->createOne()->getKey(),
            'title' => 'Sesión '.Str::random(5),
            'starts_at' => now()->addDay()->toIso8601String(),
            'ends_at' => now()->addDay()->addHours(2)->toIso8601String(),
            'status' => 'scheduled',
        ];
    }
}
