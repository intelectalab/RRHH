<?php

namespace App\Modules\Recruiting\Database\Factories;

use App\Modules\Recruiting\Infrastructure\Models\Offer;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;

/**
 * Oferta en borrador sobre una postulación nueva.
 *
 * @extends Factory<Offer>
 */
class OfferFactory extends Factory
{
    protected $model = Offer::class;

    public function definition(): array
    {
        return [
            'application_id' => fn (): string => ApplicationSeed::create(),
            'job_requisition_id' => fn (array $a): ?string => DB::table('applications')->where('id', $a['application_id'])->value('job_requisition_id'),
            'version' => 1,
            'base_salary' => '3500.00',
            'currency' => 'PEN',
            'proposed_start_date' => LocalDate::today()->addMonth()->toDateString(),
            'status' => 'draft',
        ];
    }
}
