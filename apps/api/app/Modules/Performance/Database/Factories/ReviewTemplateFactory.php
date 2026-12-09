<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\ReviewTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ReviewTemplate>
 */
class ReviewTemplateFactory extends Factory
{
    protected $model = ReviewTemplate::class;

    public function definition(): array
    {
        return ['name' => 'Formulario '.Str::random(5), 'status' => 'draft', 'version' => 1];
    }
}
