<?php

namespace App\Modules\Timesheets\Infrastructure\Models;

use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tabla project_members (TSH-1).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $project_id
 * @property mixed $employment_id
 * @property mixed $role
 * @property mixed $starts_on
 * @property mixed $ends_on
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class ProjectMember extends Model
{
    use BelongsToTenant;
    use HasUuids;

    protected $table = 'project_members';

    protected $guarded = ['id', 'tenant_id'];
}
