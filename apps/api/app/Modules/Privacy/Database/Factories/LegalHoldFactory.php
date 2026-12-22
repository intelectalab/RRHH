<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\LegalHold;
use App\Shared\Tenancy\TenancyScope;
use App\Shared\Time\LocalDate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PRI-6 · Retención por litigio.
 *
 * @extends Factory<LegalHold>
 */
class LegalHoldFactory extends Factory
{
    protected $model = LegalHold::class;

    public function definition(): array
    {
        return ['name' => 'Retención '.Str::random(5), 'reason' => 'Litigio de prueba', 'person_id' => fn (): string => self::person(), 'starts_on' => LocalDate::string()];
    }

    /** Persona mínima de la organización activa (sin depender de modelos de otros módulos). */
    public static function person(): string
    {
        $id = (string) Str::uuid();
        DB::table('people')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'first_names' => 'Persona', 'paternal_surname' => Str::random(6)]);

        return $id;
    }
}
