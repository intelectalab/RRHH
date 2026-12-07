<?php

namespace App\Modules\Timesheets\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla project_tasks (TSH-1).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $project_id
 * @property mixed $code
 * @property mixed $name
 * @property mixed $is_billable
 * @property mixed $status
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class ProjectTask extends Model
{
    use BelongsToTenant;
    use HasUuids;
    use SoftDeletes;

    protected $table = 'project_tasks';

    protected $guarded = ['id', 'tenant_id'];
}
