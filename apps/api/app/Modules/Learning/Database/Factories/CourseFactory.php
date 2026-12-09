<?php

namespace App\Modules\Learning\Database\Factories;

use App\Modules\Learning\Infrastructure\Models\Course;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Course>
 */
class CourseFactory extends Factory
{
    protected $model = Course::class;

    public function definition(): array
    {
        return [
            'code' => 'CUR-'.strtoupper(Str::random(6)),
            'title' => 'Curso '.Str::random(6),
            'modality' => 'self_paced',
            'status' => 'draft',
        ];
    }
}
