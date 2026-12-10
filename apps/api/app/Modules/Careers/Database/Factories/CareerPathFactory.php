<?php

namespace App\Modules\Careers\Database\Factories;

use App\Modules\Careers\Infrastructure\Models\CareerPath;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CAR-2 · Ruta de carrera (tabla career_paths).
 *
 * @extends Factory<CareerPath>
 */
class CareerPathFactory extends Factory
{
    protected $model = CareerPath::class;

    public function definition(): array
    {
        return [
            'name' => 'Ruta '.Str::random(6),
            'status' => 'active',
        ];
    }
}
