<?php

namespace App\Modules\Careers\Database\Factories;

use App\Modules\Careers\Infrastructure\Models\PotentialQuestionnaire;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CAR-6 · Cuestionario de potencial de la matriz 9-box (tabla potential_questionnaires).
 *
 * @extends Factory<PotentialQuestionnaire>
 */
class PotentialQuestionnaireFactory extends Factory
{
    protected $model = PotentialQuestionnaire::class;

    public function definition(): array
    {
        return [
            'name' => 'Potencial '.Str::random(6),
            'criteria' => json_encode([['key' => 'aprendizaje', 'label' => 'Agilidad de aprendizaje', 'weight' => 1]]),
            'low_cutoff' => '2.50',
            'high_cutoff' => '4.00',
            'status' => 'active',
        ];
    }
}
