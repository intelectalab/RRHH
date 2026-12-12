<?php

namespace App\Modules\WhiteLabel\Database\Factories;

use App\Modules\WhiteLabel\Infrastructure\Models\TenantDomain;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * WLB-2 · Dominio propio de la organización (tabla de plataforma; la aplicación la cambia por funciones SECURITY DEFINER).
 *
 * @extends Factory<TenantDomain>
 */
class TenantDomainFactory extends Factory
{
    protected $model = TenantDomain::class;

    public function definition(): array
    {
        return ['domain' => strtolower(Str::random(10)).'.example.com', 'kind' => 'custom', 'is_primary' => false, 'verification_token' => strtolower(Str::random(32))];
    }
}
