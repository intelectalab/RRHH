<?php

namespace App\Modules\Learning\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Learning\Infrastructure\Models\Certificate;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Certificate>
 */
class CertificateFactory extends Factory
{
    protected $model = Certificate::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'title' => 'Certificado '.Str::random(5),
            'issued_on' => LocalDate::string(),
            'verification_code' => strtoupper(Str::random(12)),
            'is_external' => true,
        ];
    }
}
