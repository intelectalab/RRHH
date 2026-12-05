<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\AttendanceCorrectionRequestFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla attendance_correction_requests · Solicitud de regularización de una marca (ASI-9, ME-14).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property mixed $work_date
 * @property string $requested_by_user_id
 * @property string $kind
 * @property mixed $proposed_punched_at
 * @property string|null $proposed_kind
 * @property string|null $target_punch_id
 * @property string $reason
 * @property string $status
 * @property string|null $workflow_instance_id
 * @property string|null $resolved_by_user_id
 * @property mixed $resolved_at
 * @property string|null $evidence_file_id
 * @property string|null $decision_reason
 * @property string|null $resulting_punch_id
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class AttendanceCorrectionRequest extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<AttendanceCorrectionRequestFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'attendance_correction_requests';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [];

    protected static function newFactory(): AttendanceCorrectionRequestFactory
    {
        return AttendanceCorrectionRequestFactory::new();
    }
}
