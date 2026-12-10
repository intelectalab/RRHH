<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\CoreHR\Database\Factories\EmploymentFactory;
use App\Modules\Identity\Database\Factories\UserFactory;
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
            'about_employment_id' => fn (): string => (string) EmploymentFactory::new()->createOne()->getKey(),
            'author_user_id' => fn (): string => (string) UserFactory::new()->createOne()->getKey(),
            'kind' => 'praise',
            'content' => 'Buen trabajo',
            'visibility' => 'recipient',
        ];
    }
}
