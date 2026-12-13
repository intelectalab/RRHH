<?php

namespace App\Modules\WhatsApp\Database\Factories;

use App\Modules\WhatsApp\Application\Contacts;
use App\Modules\WhatsApp\Infrastructure\Models\WhatsAppContact;
use App\Shared\Security\FieldCipher;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WHA-1 · Número vinculado de una persona mínima de la organización activa.
 *
 * @extends Factory<WhatsAppContact>
 */
class WhatsAppContactFactory extends Factory
{
    protected $model = WhatsAppContact::class;

    public function definition(): array
    {
        $phone = '+519'.random_int(10000000, 99999999);

        return ['person_id' => fn (): string => self::person(), 'phone_hash' => Contacts::hash($phone), 'phone_enc' => FieldCipher::encrypt($phone),
            'status' => WhatsAppContact::LINKED, 'verified_at' => now(), 'opted_in_at' => now()];
    }

    /** Persona mínima de la organización activa (sin depender de modelos de otros módulos). */
    public static function person(): string
    {
        $id = (string) Str::uuid();
        DB::table('people')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'first_names' => 'Persona', 'paternal_surname' => Str::random(6)]);

        return $id;
    }
}
