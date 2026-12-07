<?php

namespace App\Modules\Timesheets\Infrastructure\Models;

use App\Modules\Timesheets\Database\Factories\ProjectFactory;
use App\Shared\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Tabla projects (TSH-1).
 *
 * @property string $id
 * @property string $tenant_id
 * @property mixed $code
 * @property mixed $name
 * @property mixed $client_name
 * @property mixed $legal_entity_id
 * @property mixed $cost_center_id
 * @property mixed $manager_employment_id
 * @property mixed $starts_on
 * @property mixed $ends_on
 * @property mixed $budget_hours
 * @property mixed $status
 * @property mixed $is_billable
 * @property mixed $created_at
 * @property mixed $updated_at
 */
class Project extends Model
{
    use BelongsToTenant;

    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    use HasUuids;
    use SoftDeletes;

    protected $table = 'projects';

    protected $guarded = ['id', 'tenant_id', 'lock_version'];

    protected static function newFactory(): ProjectFactory
    {
        return ProjectFactory::new();
    }
}
