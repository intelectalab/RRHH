<?php

namespace App\Modules\Learning\Database\Factories;

use App\Modules\Learning\Infrastructure\Models\CourseCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CourseCategory>
 */
class CourseCategoryFactory extends Factory
{
    protected $model = CourseCategory::class;

    public function definition(): array
    {
        return [
            'code' => 'CAT-'.strtoupper(Str::random(6)),
            'name' => 'Categoría '.Str::random(5),
        ];
    }
}
