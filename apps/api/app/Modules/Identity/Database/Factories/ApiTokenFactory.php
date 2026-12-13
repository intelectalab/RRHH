<?php

namespace App\Modules\Identity\Database\Factories;

use App\Modules\Identity\Infrastructure\Models\ApiToken;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * API-1 · Token de API de servicio (sin dueño: solo para el arnés de aislamiento; los de verdad los crea ApiTokenService).
 *
 * @extends Factory<ApiToken>
 */
class ApiTokenFactory extends Factory
{
    protected $model = ApiToken::class;

    public function definition(): array
    {
        $prefix = Str::lower(Str::random(8));

        return ['name' => 'Integración '.Str::random(5), 'token_prefix' => $prefix, 'token_hash' => hash('sha256', 'ghr_'.$prefix.'_'.Str::random(40)),
            'scopes' => '{people.employees.view}', 'kind' => 'service'];
    }
}
