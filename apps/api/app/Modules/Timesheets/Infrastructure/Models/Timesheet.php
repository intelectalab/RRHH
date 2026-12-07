<?php

namespace App\Modules\Timesheets\Infrastructure\Models;

use App\Modules\Timesheets\Database\Factories\TimesheetFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla timesheets · Hoja de tiempo semanal de una relación laboral (TSH-2, ME-18).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $employment_id
 * @property mixed $period_start
 * @property mixed $period_end
 * @property string $status
 * @property string $total_hours
 * @property string|null $workflow_instance_id
 * @property mixed $submitted_at
 * @property mixed $approved_at
 * @property string|null $justification
 * @property string|null $decided_by_user_id
 * @property string|null $decision_reason
 * @property mixed $locked_at
 * @property int $lock_version
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class Timesheet extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<TimesheetFactory> */
    use HasFactory;

    use HasUuids;

    protected $table = 'timesheets';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    public function day(string $field): string
    {
        return substr((string) $this->getAttribute($field), 0, 10);
    }

    protected static function newFactory(): TimesheetFactory
    {
        return TimesheetFactory::new();
    }
}
