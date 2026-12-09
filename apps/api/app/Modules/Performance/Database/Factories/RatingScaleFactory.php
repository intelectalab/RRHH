<?php

namespace App\Modules\Performance\Database\Factories;

use App\Modules\Performance\Infrastructure\Models\RatingScale;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<RatingScale>
 */
class RatingScaleFactory extends Factory
{
    protected $model = RatingScale::class;

    public function definition(): array
    {
        return ['name' => 'Escala '.Str::random(5), 'min_value' => '1.00', 'max_value' => '5.00', 'status' => 'active'];
    }
}
