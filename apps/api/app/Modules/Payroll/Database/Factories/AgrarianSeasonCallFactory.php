<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\AgrarianSeasonCall;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Datos de prueba de AgrarianSeasonCall (pruebas de aislamiento y de la API).
 *
 * @extends Factory<AgrarianSeasonCall>
 */
class AgrarianSeasonCallFactory extends Factory
{
    protected $model = AgrarianSeasonCall::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => PayrollRunFactory::legalEntity(),
            'season_name' => 'Temporada de prueba',
            'season_starts_on' => '2027-01-15',
        ];
    }
}
