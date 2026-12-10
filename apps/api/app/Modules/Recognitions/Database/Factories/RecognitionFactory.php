<?php

namespace App\Modules\Recognitions\Database\Factories;

use App\Modules\Identity\Database\Factories\UserFactory;
use App\Modules\Recognitions\Infrastructure\Models\CompanyValue;
use App\Modules\Recognitions\Infrastructure\Models\Recognition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * REC-2 · Reconocimiento a un compañero (tabla recognitions).
 *
 * @extends Factory<Recognition>
 */
class RecognitionFactory extends Factory
{
    protected $model = Recognition::class;

    public function definition(): array
    {
        return [
            'giver_user_id' => fn (): string => (string) UserFactory::new()->createOne()->getKey(),
            'company_value_id' => fn (): string => (string) CompanyValue::factory()->createOne()->getKey(),
            'message' => 'Gracias por tu apoyo',
            'visibility' => 'public',
        ];
    }
}
