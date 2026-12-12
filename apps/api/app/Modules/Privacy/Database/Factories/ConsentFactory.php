<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\Consent;
use App\Modules\Privacy\Infrastructure\Models\ProcessingPurpose;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PRI-1 · Consentimiento dado por una persona o un candidato.
 *
 * @extends Factory<Consent>
 */
class ConsentFactory extends Factory
{
    protected $model = Consent::class;

    public function definition(): array
    {
        return ['person_id' => fn (): string => self::person(), 'processing_purpose_id' => ProcessingPurpose::factory(), 'version' => '1.0', 'text_hash' => hash('sha256', 'Texto de prueba'), 'status' => 'granted', 'granted_at' => now(), 'channel' => 'portal'];
    }

    /** Persona mínima de la organización activa (sin depender de modelos de otros módulos). */
    public static function person(): string
    {
        $id = (string) Str::uuid();
        DB::table('people')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'first_names' => 'Persona', 'paternal_surname' => Str::random(6)]);

        return $id;
    }
}
