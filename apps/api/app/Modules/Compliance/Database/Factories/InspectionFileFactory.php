<?php

namespace App\Modules\Compliance\Database\Factories;

use App\Modules\Compliance\Database\Factories\ComplianceObligationFactory;
use App\Modules\Compliance\Infrastructure\Models\InspectionFile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * CUM-6 · Expediente de inspección (tabla inspection_dossiers).
 *
 * @extends Factory<InspectionFile>
 */
class InspectionFileFactory extends Factory
{
    protected $model = InspectionFile::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => ComplianceObligationFactory::entity(),
            'title' => 'Expediente '.Str::random(6),
            'period_from' => '2026-01-01',
            'period_to' => '2026-03-31',
            'status' => 'building',
            'dossier_scope' => '{"employment_ids":[]}',
        ];
    }
}
