<?php

namespace App\Modules\Recognitions\Database\Factories;

use App\Modules\Recognitions\Infrastructure\Models\CompanyValue;
use App\Modules\Recognitions\Infrastructure\Models\RecognitionBadge;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * REC-1 · Insignia asociada a un valor (tabla recognition_badges).
 *
 * @extends Factory<RecognitionBadge>
 */
class RecognitionBadgeFactory extends Factory
{
    protected $model = RecognitionBadge::class;

    public function definition(): array
    {
        return [
            'company_value_id' => fn (): string => (string) CompanyValue::factory()->createOne()->getKey(),
            'name' => 'Insignia '.Str::random(5),
            'status' => 'active',
        ];
    }
}
