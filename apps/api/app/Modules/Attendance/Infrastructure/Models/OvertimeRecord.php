<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla overtime_records · Sobretiempo calificado por día y tramo (BHO-2).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property string|null $attendance_day_id
 * @property string|null $overtime_request_id
 * @property mixed $work_date
 * @property int $minutes
 * @property string $tier
 * @property string $compensation
 * @property string $status
 * @property string|null $payroll_incident_id
 * @property string|null $approved_by_user_id
 * @property mixed $decided_at
 * @property string|null $decision_reason
 * @property array<string, mixed>|null $explanation
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class OvertimeRecord extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'overtime_records';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['explanation' => 'array'];
}
