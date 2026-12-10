<?php

namespace App\Modules\Surveys\Database\Factories;

use App\Modules\Surveys\Infrastructure\Models\Survey;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Survey>
 */
class SurveyFactory extends Factory
{
    protected $model = Survey::class;

    public function definition(): array
    {
        return [
            'title' => 'Clima '.Str::random(6),
            'kind' => 'climate',
            'is_anonymous' => true,
            'min_responses_per_segment' => 5,
            'status' => 'draft',
            'dimensions' => '{"leadership"}',
        ];
    }
}
