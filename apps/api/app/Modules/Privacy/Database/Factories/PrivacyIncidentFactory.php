<?php

namespace App\Modules\Privacy\Database\Factories;

use App\Modules\Privacy\Infrastructure\Models\PrivacyIncident;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * PRI-4 · Incidente de seguridad de datos personales.
 *
 * @extends Factory<PrivacyIncident>
 */
class PrivacyIncidentFactory extends Factory
{
    protected $model = PrivacyIncident::class;

    public function definition(): array
    {
        return ['title' => 'Incidente '.Str::random(5), 'detected_at' => now(), 'notification_due_at' => now()->addDay(), 'description_enc' => Crypt::encryptString('Incidente de prueba'), 'status' => 'detected'];
    }
}
