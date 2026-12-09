<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\ReviewCycle;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ReviewCycle>
 */
class ReviewCycleFactory extends Factory
{
    protected $model = ReviewCycle::class;

    public function definition(): array
    {
        return ['name' => 'Campaña '.Str::random(5), 'review_template_id' => ReviewTemplateFactory::new(), 'kind' => 'd180', 'period_start' => '2026-01-01',
            'period_end' => '2026-12-31', 'status' => 'draft'];
    }
}
