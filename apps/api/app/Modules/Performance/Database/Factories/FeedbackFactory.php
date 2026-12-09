<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\CoreHR\Infrastructure\Models\Employment;
use App\Modules\Identity\Infrastructure\Models\User;
use App\Modules\Performance\Infrastructure\Models\Feedback;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Feedback>
 */
class FeedbackFactory extends Factory
{
    protected $model = Feedback::class;

    public function definition(): array
    {
        return [
            'about_employment_id' => fn (): string => (string) Employment::factory()->create()->getKey(),
            'author_user_id' => fn (): string => (string) User::factory()->create()->getKey(),
            'kind' => 'praise',
            'content' => 'Buen trabajo',
            'visibility' => 'recipient',
        ];
    }
}
