<?php

namespace App\Modules\Integrations\Database\Factories;

use App\Modules\Integrations\Infrastructure\Models\CalendarLink;
use App\Modules\Integrations\Infrastructure\Models\Integration;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Calendario conectado por un usuario a una integración de calendario de la organización actual.
 *
 * @extends Factory<CalendarLink>
 */
class CalendarLinkFactory extends Factory
{
    protected $model = CalendarLink::class;

    public function definition(): array
    {
        return [
            'user_id' => function (): string {
                // Sin importar el modelo de Identity (límite entre módulos): un usuario mínimo de la organización.
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'display_name' => 'Usuario '.Str::random(4), 'status' => 'active']);

                return $id;
            },
            'integration_id' => Integration::factory()->state(['connector_code' => 'google_calendar', 'status' => 'active']),
            'status' => 'active',
        ];
    }
}
