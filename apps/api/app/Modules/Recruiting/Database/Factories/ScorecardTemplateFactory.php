<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\ScorecardTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Formulario de entrevista en borrador, escala de 1 a 5.
 *
 * @extends Factory<ScorecardTemplate>
 */
class ScorecardTemplateFactory extends Factory
{
    protected $model = ScorecardTemplate::class;

    public function definition(): array
    {
        return ['name' => 'Formulario '.Str::random(5), 'guide' => 'Guía de entrevista', 'status' => 'draft', 'version' => 1, 'scale_min' => 1, 'scale_max' => 5];
    }
}
