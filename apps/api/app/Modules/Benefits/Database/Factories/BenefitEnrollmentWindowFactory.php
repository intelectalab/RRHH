<?php

namespace App\Modules\Benefits\Database\Factories;

use App\Modules\Benefits\Infrastructure\Models\BenefitEnrollmentWindow;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * BNF-3 · Ventana de inscripción (tabla benefit_enrollment_windows).
 *
 * @extends Factory<BenefitEnrollmentWindow>
 */
class BenefitEnrollmentWindowFactory extends Factory
{
    protected $model = BenefitEnrollmentWindow::class;

    public function definition(): array
    {
        return [
            'name' => 'Ventana '.Str::random(6),
            'opens_on' => LocalDate::string(),
            'closes_on' => LocalDate::today()->addDays(30)->toDateString(),
            'status' => 'active',
        ];
    }
}
