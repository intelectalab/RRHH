<?php

namespace App\Modules\Attendance\Database\Factories;

use App\Modules\Absences\Database\Factories\AbsenceRequestFactory;
use App\Modules\Attendance\Infrastructure\Models\AttendanceCorrectionRequest;
use App\Shared\Tenancy\TenancyScope;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Regularización pendiente de una relación laboral nueva de la organización actual.
 *
 * @extends Factory<AttendanceCorrectionRequest>
 */
class AttendanceCorrectionRequestFactory extends Factory
{
    protected $model = AttendanceCorrectionRequest::class;

    public function definition(): array
    {
        return [
            'employment_id' => fn (): string => AbsenceRequestFactory::employment(),
            'work_date' => '2026-03-02',
            'requested_by_user_id' => function (): string {
                // Sin importar el modelo de Identity (límite entre módulos): un usuario mínimo de la organización.
                $id = (string) Str::uuid();
                DB::table('users')->insert(['id' => $id, 'tenant_id' => TenancyScope::requireTenant(), 'display_name' => 'Solicitante', 'status' => 'active']);

                return $id;
            },
            'kind' => 'missing_punch',
            'proposed_punched_at' => '2026-03-02 22:00:00+00',
            'proposed_kind' => 'out',
            'reason' => 'Olvidé marcar',
            'status' => 'pending',
        ];
    }
}
