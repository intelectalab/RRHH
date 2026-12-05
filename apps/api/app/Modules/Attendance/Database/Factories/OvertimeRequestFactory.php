<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Attendance\Infrastructure\Models\OvertimeRequest;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Solicitud de horas extra pendiente de una relación laboral nueva de la organización actual.
 *
 * @extends Factory<OvertimeRequest>
 */
class OvertimeRequestFactory extends Factory
{
    protected $model = OvertimeRequest::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'work_date' => '2026-03-02',
            'planned_minutes' => 60,
            'reason' => 'Cierre de mes',
            'requested_by_user_id' => function (): string {
                // Sin importar el modelo de Identity (límite entre módulos): un usuario mínimo de la organización.
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'display_name' => 'Solicitante', 'status' => 'active']);

                return $id;
            },
            'status' => 'pending',
            'compensation' => 'pay',
        ];
    }
}
