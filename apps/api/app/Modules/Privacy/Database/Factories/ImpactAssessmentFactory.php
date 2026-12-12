<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\ImpactAssessment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * PRI-5 · Evaluación de impacto versionada.
 *
 * @extends Factory<ImpactAssessment>
 */
class ImpactAssessmentFactory extends Factory
{
    protected $model = ImpactAssessment::class;

    public function definition(): array
    {
        return ['title' => 'Evaluación '.Str::random(5), 'processing_kind' => 'other', 'status' => 'draft', 'version' => 1];
    }
}
