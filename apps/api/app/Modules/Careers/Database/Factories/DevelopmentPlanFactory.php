<?php

namespace App\Modules\Careers\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Careers\Infrastructure\Models\DevelopmentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CAR-1 · Plan de desarrollo individual (tabla development_plans).
 *
 * @extends Factory<DevelopmentPlan>
 */
class DevelopmentPlanFactory extends Factory
{
    protected $model = DevelopmentPlan::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'title' => 'Plan '.Str::random(6),
            'origin' => 'manager',
            'status' => 'draft',
        ];
    }
}
