<?php

namespace App\Modules\Benefits\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Benefits\Infrastructure\Models\Benefit;
use App\Modules\Benefits\Infrastructure\Models\BenefitEnrollment;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * BNF-3 · Inscripción a un beneficio (tabla benefit_enrollments).
 *
 * @extends Factory<BenefitEnrollment>
 */
class BenefitEnrollmentFactory extends Factory
{
    protected $model = BenefitEnrollment::class;

    public function definition(): array
    {
        return [
            'benefit_id' => fn (): string => (string) Benefit::factory()->createOne()->getKey(),
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'status' => 'requested',
            'starts_on' => LocalDate::string(),
        ];
    }
}
