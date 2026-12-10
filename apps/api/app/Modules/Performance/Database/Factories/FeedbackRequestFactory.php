<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\CoreHR\Database\Factories\EmploymentFactory;
use App\Modules\Identity\Database\Factories\UserFactory;
use App\Modules\Performance\Infrastructure\Models\FeedbackRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FeedbackRequest>
 */
class FeedbackRequestFactory extends Factory
{
    protected $model = FeedbackRequest::class;

    public function definition(): array
    {
        return [
            'requester_user_id' => fn (): string => (string) UserFactory::new()->createOne()->getKey(),
            'about_employment_id' => fn (): string => (string) EmploymentFactory::new()->createOne()->getKey(),
            'asked_user_id' => fn (): string => (string) UserFactory::new()->createOne()->getKey(),
            'question' => '¿Cómo me fue en la presentación?',
            'status' => 'pending',
        ];
    }
}
