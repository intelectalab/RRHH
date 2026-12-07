<?php

namespace App\Modules\Payroll\Database\Factories;

use App\Modules\Payroll\Infrastructure\Models\Contractor;
use App\Shared\Security\FieldCipher;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Datos de prueba de Contractor (pruebas de aislamiento y de la API).
 *
 * @extends Factory<Contractor>
 */
class ContractorFactory extends Factory
{
    protected $model = Contractor::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => PayrollRunFactory::legalEntity(),
            'business_name' => 'Prestador '.Str::random(6),
            'tax_id_enc' => fn (): string => FieldCipher::encrypt('10'.random_int(100000000, 999999999)),
            'tax_id_hash' => fn (): string => hash('sha256', Str::random(20)),
            'status' => 'active',
        ];
    }
}
