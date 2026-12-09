<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\RecruitmentPipeline;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<RecruitmentPipeline>
 */
class RecruitmentPipelineFactory extends Factory
{
    protected $model = RecruitmentPipeline::class;

    public function definition(): array
    {
        return [
            'name' => 'Proceso '.Str::random(6),
            'is_default' => false,
        ];
    }
}
