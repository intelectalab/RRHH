<?php

namespace App\Modules\Surveys\Database\Factories;

use App\Modules\Surveys\Infrastructure\Models\SurveyTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<SurveyTemplate>
 */
class SurveyTemplateFactory extends Factory
{
    protected $model = SurveyTemplate::class;

    public function definition(): array
    {
        return [
            'name' => 'Plantilla '.Str::random(6),
            'kind' => 'pulse',
            'questions' => json_encode([['question_code' => 'q1', 'text' => 'Pregunta', 'kind' => 'scale', 'scale_min' => 1, 'scale_max' => 5, 'dimension' => 'wellbeing']]),
        ];
    }
}
