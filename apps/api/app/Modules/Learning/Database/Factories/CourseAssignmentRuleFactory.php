<?php

namespace App\Modules\Learning\Database\Factories;

use App\Modules\Learning\Infrastructure\Models\CourseAssignmentRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CourseAssignmentRule>
 */
class CourseAssignmentRuleFactory extends Factory
{
    protected $model = CourseAssignmentRule::class;

    public function definition(): array
    {
        return [
            'course_id' => fn (): string => (string) CourseFactory::new()->createOne()->getKey(),
            'target_kind' => 'all',
            'is_active' => true,
        ];
    }
}
