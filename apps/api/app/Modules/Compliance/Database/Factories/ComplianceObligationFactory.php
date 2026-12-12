<?php

namespace App\Modules\Compliance\Database\Factories;

use App\Modules\Compliance\Infrastructure\Models\ComplianceObligation;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CUM-1 · CUM-2 · Obligación evaluada de una empresa (tabla compliance_obligations).
 *
 * @extends Factory<ComplianceObligation>
 */
class ComplianceObligationFactory extends Factory
{
    protected $model = ComplianceObligation::class;

    public function definition(): array
    {
        return [
            'legal_entity_id' => fn (): string => self::entity(),
            'name' => 'Obligación '.Str::random(6),
            'obligation_key' => 'custom:'.Str::random(8),
            'status' => 'unknown',
        ];
    }

    public static function entity(): string
    {
        $entity = (string) Str::uuid();
        DB::table('legal_entities')->insert([
            'id' => $entity, 'tenant_id' => TenancyScope::requireTenant(), 'legal_name' => 'Empresa '.Str::random(6).' S.A.C.', 'country_code' => 'PE',
            'tax_id' => '20'.random_int(100000000, 999999999), 'currency' => 'PEN', 'timezone' => 'America/Lima', 'status' => 'active',
        ]);

        return $entity;
    }
}
