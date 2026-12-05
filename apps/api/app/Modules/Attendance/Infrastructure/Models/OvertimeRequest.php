<?php

namespace App\Modules\Attendance\Infrastructure\Models;

use App\Modules\Attendance\Database\Factories\OvertimeRequestFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla overtime_requests · Solicitud o autorización de horas extra (BHO-1, ME-17).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property mixed $work_date
 * @property int $planned_minutes
 * @property string $reason
 * @property string $requested_by_user_id
 * @property string $status
 * @property string $compensation
 * @property string|null $workflow_instance_id
 * @property bool $is_after_the_fact
 * @property string|null $decided_by_user_id
 * @property mixed $decided_at
 * @property string|null $decision_reason
 * @property mixed $deleted_at
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class OvertimeRequest extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<OvertimeRequestFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'overtime_requests';

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['is_after_the_fact' => 'boolean'];

    protected static function newFactory(): OvertimeRequestFactory
    {
        return OvertimeRequestFactory::new();
    }
}
