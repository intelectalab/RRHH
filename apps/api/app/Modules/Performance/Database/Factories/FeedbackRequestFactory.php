<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\CoreHR\Infrastructure\Models\Employment;
use App\Modules\Identity\Infrastructure\Models\User;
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
            'requester_user_id' => fn (): string => (string) User::factory()->create()->getKey(),
            'about_employment_id' => fn (): string => (string) Employment::factory()->create()->getKey(),
            'asked_user_id' => fn (): string => (string) User::factory()->create()->getKey(),
            'question' => '¿Cómo me fue en la presentación?',
            'status' => 'pending',
        ];
    }
}
