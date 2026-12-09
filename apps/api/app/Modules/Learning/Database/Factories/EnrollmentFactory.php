<?php

namespace App\Modules\Learning\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Learning\Infrastructure\Models\Enrollment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Enrollment>
 */
class EnrollmentFactory extends Factory
{
    protected $model = Enrollment::class;

    public function definition(): array
    {
        return [
            'course_id' => fn (): string => (string) CourseFactory::new()->createOne(['status' => 'published'])->getKey(),
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'status' => 'not_started',
        ];
    }
}
