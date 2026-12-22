<?php

namespace App\Modules\Sst\Database\Factories;

use App\Modules\Sst\Infrastructure\Models\MedicalExam;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * SST-5 · Examen médico ocupacional (tabla occupational_exams).
 *
 * @extends Factory<MedicalExam>
 */
class MedicalExamFactory extends Factory
{
    protected $model = MedicalExam::class;

    public function definition(): array
    {
        return ['employment_id' => fn (): string => SstFactories::employment(), 'kind' => 'periodic', 'exam_on' => LocalDate::string(), 'status' => 'scheduled'];
    }
}
