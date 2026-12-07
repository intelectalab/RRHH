<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\ConstructionWork;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Datos de prueba de ConstructionWork (pruebas de aislamiento y de la API).
 *
 * @extends Factory<ConstructionWork>
 */
class ConstructionWorkFactory extends Factory
{
    protected $model = ConstructionWork::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => PayrollRunFactory::legalEntity(),
            'code' => 'OB-'.Str::random(6),
            'name' => 'Obra de prueba',
            'starts_on' => '2026-01-01',
        ];
    }
}
